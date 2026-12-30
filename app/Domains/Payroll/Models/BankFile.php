<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Models;

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Payroll\Banks\PayToSend;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Enums\BankFileStatus;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\PaidHow;
use App\Domains\Payroll\Policies\PayPolicy;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A month's approved pay to send through one bank (ADR 0086). The gym uploads
 * it, or copies it into the bank's form; nothing is sent from here. While it
 * is open, the pay in it can't be marked paid on its own, sent back or put in
 * another file, so nobody is paid twice. Once it is over, only the last 4
 * digits of each account are kept.
 *
 * @property int $id
 * @property int $organization_id
 * @property CarbonImmutable $month
 * @property Bank $bank
 * @property string|null $other_bank
 * @property int $made_by_staff_id
 * @property CarbonImmutable|null $paid_at
 * @property int|null $paid_by_staff_id
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $cancelled_by_staff_id
 * @property CarbonImmutable $created_at
 * @property-read Staff $madeBy
 * @property-read Collection<int, BankFileLine> $lines
 */
#[UsePolicy(PayPolicy::class)]
class BankFile extends Model
{
    use BelongsToOrganization;

    public function status(): BankFileStatus
    {
        return match (true) {
            $this->paid_at !== null => BankFileStatus::Paid,
            $this->cancelled_at !== null => BankFileStatus::Cancelled,
            default => BankFileStatus::Open,
        };
    }

    /**
     * Make a file for each bank with the month's approved pay not paid yet,
     * of the people whose pay they see.
     *
     * @return non-empty-list<self>
     *
     * @throws PayRefused when nobody can go in one
     */
    public static function makeAll(Organization $gym, CarbonImmutable $month, Staff $by): array
    {
        $month = $month->startOfMonth();

        return DB::transaction(function () use ($gym, $month, $by): array {
            // As marking paid locks them, so what is sorted below stays so.
            self::lockPeople(array_values(array_map(intval(...), MonthPay::people($gym, $month, $by)->modelKeys())));
            $files = [];

            foreach (PayToSend::in($gym, $month, $by)->banks as $one) {
                $file = new self;
                $file->forceFill([
                    'organization_id' => $gym->id,
                    'month' => $month,
                    'bank' => $one->transfers[0]['account']->bank,
                    'other_bank' => $one->transfers[0]['account']->other_bank,
                    'made_by_staff_id' => $by->id,
                ])->save();

                foreach ($one->transfers as $transfer) {
                    $line = new BankFileLine;
                    $line->forceFill([
                        'organization_id' => $gym->id,
                        'bank_file_id' => $file->id,
                        'month_pay_id' => $transfer['pay']->id,
                        'amount' => $transfer['amount'],
                        'holder_name' => $transfer['account']->holder_name,
                        'number' => $transfer['account']->number,
                        'last_four' => $transfer['account']->last_four,
                    ])->save();
                }

                $file->log(ActivityAction::BankFileMade, $by, ['people' => count($one->transfers), 'total' => $one->total()]);
                $files[] = $file;
            }

            return $files === [] ? throw PayRefused::nobodyForABankFile() : $files;
        });
    }

    /**
     * Mark everyone in it paid by bank transfer, once the bank paid them.
     * Whoever's transfer failed stays unpaid, and can go in the next file.
     *
     * @param  list<int>  $failedLineIds
     *
     * @throws PayRefused when it is over already, or every transfer failed
     */
    public function markPaid(CarbonImmutable $on, ?string $reference, array $failedLineIds, Staff $by): void
    {
        DB::transaction(function () use ($on, $reference, $failedLineIds, $by): void {
            $this->lockOpen();
            $how = PaidHow::of($this->organization, $on, PaymentMethod::BankTransfer, $reference);
            [$failed, $sent] = $this->lines()->with('pay')->get()->partition(fn (BankFileLine $line): bool => in_array($line->id, $failedLineIds, true));

            if ($sent->isEmpty()) {
                throw PayRefused::everyTransferFailed();
            }

            foreach ($sent as $line) {
                $line->pay->markPaid($how, $by, $this);
            }

            $this->lines()->whereKey($failed->modelKeys())->update(['released_at' => CarbonImmutable::now()]);
            $this->lines()->update(['number' => null]);
            $this->forceFill(['paid_at' => CarbonImmutable::now(), 'paid_by_staff_id' => $by->id])->save();
            $this->log(ActivityAction::BankFilePaid, $by, [
                'people' => $sent->count(),
                'failed' => $failed->count(),
                'total' => $sent->reduce(fn (Money $sum, BankFileLine $line): Money => $sum->add($line->amount), Money::zero()),
                'paid_on' => $how->on,
            ]);
        });

        $this->unsetRelation('lines');
    }

    /**
     * Cancel a file that wasn't sent, so its people can be paid another way
     * or go in the next one.
     *
     * @throws PayRefused
     */
    public function cancel(Staff $by): void
    {
        DB::transaction(function () use ($by): void {
            $this->lockOpen();
            $total = $this->total();
            $this->lines()->update(['released_at' => CarbonImmutable::now(), 'number' => null]);
            $this->forceFill(['cancelled_at' => CarbonImmutable::now(), 'cancelled_by_staff_id' => $by->id])->save();
            $this->log(ActivityAction::BankFileCancelled, $by, ['people' => $this->lines()->count(), 'total' => $total]);
        });

        $this->unsetRelation('lines');
    }

    /**
     * Keep in the money log who took the account numbers out.
     *
     * @throws PayRefused once it is paid or cancelled, as the numbers are forgotten then
     */
    public function recordDownload(Staff $by): void
    {
        DB::transaction(function () use ($by): void {
            $this->lockOpen();
            $this->log(ActivityAction::BankFileDownloaded, $by, ['people' => $this->lines()->count(), 'total' => $this->total()]);
        });
    }

    /**
     * What all its transfers come to.
     */
    public function total(): Money
    {
        return $this->lines->reduce(fn (Money $sum, BankFileLine $line): Money => $sum->add($line->amount), Money::zero());
    }

    /**
     * The bank's name in the reader's language.
     */
    public function bankName(): string
    {
        return $this->other_bank ?? __($this->bank->label());
    }

    /** @return HasMany<BankFileLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BankFileLine::class)->orderBy('id');
    }

    /** @return BelongsTo<Staff, $this> */
    public function madeBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'made_by_staff_id')->withTrashed();
    }

    /**
     * Files where every person is one whose pay the reader sees, as for
     * MonthPay::people().
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $reader): void
    {
        $branchIds = $reader->limitedToBranchIds();

        if ($branchIds !== null) {
            $query->whereDoesntHave('lines', fn (Builder $lines) => $lines->whereHas('pay.staff', fn (Builder $staff) => $staff
                ->where(fn (Builder $elsewhere) => $elsewhere
                    ->where('works_at_all_branches', true)
                    ->orWhereHas('branches', fn (Builder $branches) => $branches->whereKeyNot($branchIds)))));
        }
    }

    /**
     * @throws PayRefused when it is paid or cancelled already
     */
    private function lockOpen(): void
    {
        self::lockPeople(array_values($this->lines()->with('pay')->get()->map(fn (BankFileLine $line): int => $line->pay->staff_id)->all()));
        self::query()->whereKey($this->id)->lockForUpdate()->first();
        $this->refresh();

        if ($this->status() !== BankFileStatus::Open) {
            throw PayRefused::bankFileOver();
        }
    }

    /**
     * Always in the same order, so two people working at once wait for each
     * other rather than block each other.
     *
     * @param  list<int>  $staffIds
     */
    private static function lockPeople(array $staffIds): void
    {
        Staff::query()->withTrashed()->whereKey($staffIds)->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * @param  array<string, scalar|Money|CarbonImmutable|null>  $details
     */
    private function log(ActivityAction $action, Staff $by, array $details): void
    {
        Activity::record($action, $this, $by, null, [
            'bank' => $this->other_bank ?? $this->bank->value,
            'month' => $this->month,
            ...$details,
        ]);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'month' => 'immutable_date',
            'bank' => Bank::class,
            'made_by_staff_id' => 'integer',
            'paid_at' => 'immutable_datetime',
            'paid_by_staff_id' => 'integer',
            'cancelled_at' => 'immutable_datetime',
            'cancelled_by_staff_id' => 'integer',
        ];
    }
}
