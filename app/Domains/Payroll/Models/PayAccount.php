<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Models;

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Enums\PayAccountNews;
use App\Domains\Payroll\Enums\PayAccountStatus;
use App\Domains\Payroll\Events\PayAccountChanged;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Policies\PayPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * The bank account a staff member's pay is sent to (ADR 0086). They enter it
 * themselves, or whoever prepares their pay does; it waits until an owner
 * confirms it, and the one before stays in use until then. One an owner
 * enters counts at once. The number is kept encrypted, and only its last 4
 * digits go in the money log and in messages. Those replaced aren't kept.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $staff_id
 * @property PayAccountStatus $status
 * @property Bank $bank
 * @property string|null $other_bank
 * @property string $holder_name
 * @property string $number
 * @property string $last_four
 * @property int $entered_by_staff_id
 * @property CarbonImmutable|null $answered_at
 * @property int|null $answered_by_staff_id
 * @property string|null $refuse_reason
 * @property CarbonImmutable $created_at
 * @property-read Staff $staff
 * @property-read Staff $enteredBy
 */
#[Hidden(['number'])]
#[UsePolicy(PayPolicy::class)]
class PayAccount extends Model
{
    use BelongsToOrganization;

    public const FEWEST_DIGITS = 6;

    public const MOST_DIGITS = 24;

    /**
     * Enter the account someone's pay goes to. Unless an owner enters it, it
     * waits for one; either way it takes the place of one still waiting.
     *
     * @param  string|null  $otherBank  the name of a bank not in the list
     * @param  string  $number  digits, with or without spaces and dashes
     *
     * @throws PayRefused
     */
    public static function enter(Staff $person, Bank $bank, ?string $otherBank, string $holderName, string $number, Staff $by): self
    {
        $number = (string) preg_replace('/[\s-]+/', '', $number);
        $otherBank = $bank === Bank::Other ? trim((string) $otherBank) : null;
        $holderName = trim($holderName);

        if ($otherBank === '') {
            throw PayRefused::noBankName();
        }

        if ($holderName === '') {
            throw PayRefused::noHolderName();
        }

        if (preg_match('/^\d{'.self::FEWEST_DIGITS.','.self::MOST_DIGITS.'}$/D', $number) !== 1) {
            throw PayRefused::notAnAccountNumber(self::FEWEST_DIGITS, self::MOST_DIGITS);
        }

        if (! app(Packages::class)->includes(Feature::StaffPay, Organization::query()->findOrFail($person->organization_id))) {
            throw PayRefused::notInPackage();
        }

        return DB::transaction(function () use ($person, $bank, $otherBank, $holderName, $number, $by): self {
            self::lock($person->id);
            $inUse = self::of([$person->id])[$person->id][PayAccountStatus::InUse->value] ?? null;

            if ($inUse !== null && $inUse->bank === $bank && $inUse->other_bank === $otherBank && $inUse->number === $number && $inUse->holder_name === $holderName) {
                throw PayRefused::accountAlreadyInUse();
            }

            $byAnOwner = $by->role === StaffRole::Owner;
            $waited = self::query()->where('staff_id', $person->id)->where('status', PayAccountStatus::Waiting)->exists();
            self::query()->where('staff_id', $person->id)->when(! $byAnOwner, fn ($query) => $query->whereNot('status', PayAccountStatus::InUse))->delete();

            $account = new self;
            $account->forceFill([
                'organization_id' => $person->organization_id,
                'staff_id' => $person->id,
                'status' => $byAnOwner ? PayAccountStatus::InUse : PayAccountStatus::Waiting,
                'bank' => $bank,
                'other_bank' => $otherBank,
                'holder_name' => $holderName,
                'number' => $number,
                'last_four' => substr($number, -4),
                'entered_by_staff_id' => $by->id,
                'answered_at' => $byAnOwner ? CarbonImmutable::now() : null,
                'answered_by_staff_id' => $byAnOwner ? $by->id : null,
            ])->save();

            $account->log(ActivityAction::PayAccountEntered, $by, ['in_use' => $byAnOwner, 'was_last_four' => $inUse?->last_four]);
            PayAccountChanged::dispatch($person, $byAnOwner ? PayAccountNews::Set : PayAccountNews::Entered, $account->last_four, $by, $waited);

            return $account;
        });
    }

    /**
     * Confirm it, for an owner, so their pay goes to it from now on.
     *
     * @throws PayRefused when it no longer waits, such as when another was entered since
     */
    public function confirm(Staff $by): void
    {
        DB::transaction(function () use ($by): void {
            $this->lockWaiting();
            $before = self::query()->where('staff_id', $this->staff_id)->where('status', PayAccountStatus::InUse)->first();
            $before?->delete();
            $this->answer(PayAccountStatus::InUse, $by);
            $this->log(ActivityAction::PayAccountConfirmed, $by, ['was_last_four' => $before?->last_four]);
            PayAccountChanged::dispatch($this->staff, PayAccountNews::Confirmed, $this->last_four, $by);
        });
    }

    /**
     * Refuse it, for an owner, with a reason the person reads. The one before
     * stays in use.
     *
     * @throws PayRefused
     */
    public function refuse(Staff $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw PayRefused::noReason();
        }

        DB::transaction(function () use ($by, $reason): void {
            $this->lockWaiting();
            $this->answer(PayAccountStatus::Refused, $by, trim($reason));
            $this->log(ActivityAction::PayAccountRefused, $by, ['reason' => trim($reason)]);
            PayAccountChanged::dispatch($this->staff, PayAccountNews::Refused, $this->last_four, $by);
        });
    }

    /**
     * Take the account away, so they are paid another way.
     */
    public function remove(Staff $by): void
    {
        DB::transaction(function () use ($by): void {
            self::lock($this->staff_id);

            if (self::query()->whereKey($this->id)->delete() === 0) {
                throw PayRefused::accountChanged();
            }

            $this->log(ActivityAction::PayAccountRemoved, $by);
            PayAccountChanged::dispatch($this->staff, PayAccountNews::Removed, $this->last_four, $by);
        });
    }

    /**
     * The people's accounts, by staff id and status.
     *
     * @param  list<int>  $staffIds
     * @return array<int, array<string, self>>
     */
    public static function of(array $staffIds): array
    {
        $accounts = array_fill_keys($staffIds, []);

        foreach (self::query()->with('enteredBy.user')->whereIn('staff_id', $staffIds)->get() as $account) {
            $accounts[$account->staff_id][$account->status->value] = $account;
        }

        return $accounts;
    }

    /**
     * The bank's name in the reader's language.
     */
    public function bankName(): string
    {
        return $this->other_bank ?? __($this->bank->label());
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'entered_by_staff_id')->withTrashed();
    }

    /**
     * @throws PayRefused
     */
    private function lockWaiting(): void
    {
        self::lock($this->staff_id);
        $now = self::query()->find($this->id);

        if ($now?->status !== PayAccountStatus::Waiting) {
            throw PayRefused::accountChanged();
        }
    }

    private function answer(PayAccountStatus $status, Staff $by, ?string $reason = null): void
    {
        $this->forceFill(['status' => $status, 'answered_at' => CarbonImmutable::now(), 'answered_by_staff_id' => $by->id, 'refuse_reason' => $reason])->save();
    }

    /**
     * @param  array<string, scalar|null>  $details
     */
    private function log(ActivityAction $action, Staff $by, array $details = []): void
    {
        // About the person, as the accounts themselves aren't kept.
        Activity::record($action, $this->staff, $by, null, [
            'person' => $this->staff->user->name,
            'bank' => $this->other_bank ?? $this->bank->value,
            'last_four' => $this->last_four,
            ...$details,
        ]);
    }

    private static function lock(int $staffId): void
    {
        Staff::query()->withTrashed()->whereKey($staffId)->lockForUpdate()->first();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'staff_id' => 'integer',
            'status' => PayAccountStatus::class,
            'bank' => Bank::class,
            'number' => 'encrypted',
            'entered_by_staff_id' => 'integer',
            'answered_at' => 'immutable_datetime',
            'answered_by_staff_id' => 'integer',
        ];
    }
}
