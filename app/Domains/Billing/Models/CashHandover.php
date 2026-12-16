<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Enums\CashHandoverKind;
use App\Domains\Billing\Enums\CashHandoverStatus;
use App\Domains\Billing\Events\CashHandedOver;
use App\Domains\Billing\Exceptions\CashHandoverRefused;
use App\Domains\Billing\Policies\CashHandoverPolicy;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Cash a staff member took out of their drawer at a branch and handed to an
 * owner, manager or accountant, or banked (ADR 0070). It comes off their
 * next cash count there as soon as it is recorded, and stays with that count
 * once it closes. The person it was handed to confirms it; one not confirmed
 * within a day is flagged in the money log. It can be cancelled, with a
 * reason, until it is confirmed or counted.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $branch_id
 * @property int $staff_id
 * @property CashHandoverKind $kind
 * @property Money $amount
 * @property int|null $to_staff_id
 * @property string|null $bank_reference
 * @property string|null $slip_path
 * @property string|null $note
 * @property CarbonImmutable $handed_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancel_reason
 * @property CarbonImmutable|null $flagged_unconfirmed_at
 * @property int|null $cash_count_id
 * @property-read Branch $branch
 * @property-read Staff $staff
 * @property-read Staff|null $toStaff
 */
#[UsePolicy(CashHandoverPolicy::class)]
class CashHandover extends Model
{
    use BelongsToOrganization;

    /** The roles cash is handed to. */
    public const ROLES_THAT_RECEIVE = [StaffRole::Owner, StaffRole::Manager, StaffRole::Accountant];

    /** How long a person has to confirm before it is flagged. */
    public const CONFIRM_WITHIN_HOURS = 24;

    /**
     * Hand cash from the staff member's drawer at the branch to a person.
     *
     * @throws CashHandoverRefused
     */
    public static function handTo(Staff $by, Branch $branch, Money $amount, Staff $to, ?string $note = null): self
    {
        if ($to->getKey() === $by->getKey() || $to->organization_id !== $by->organization_id || $to->trashed() || ! in_array($to->role, self::ROLES_THAT_RECEIVE, true)) {
            throw CashHandoverRefused::notSomeoneWhoReceivesCash();
        }

        return self::record($by, $branch, $amount, CashHandoverKind::ToStaff, $to, null, $note);
    }

    /**
     * Bank cash from the staff member's drawer at the branch.
     *
     * @throws CashHandoverRefused
     */
    public static function bank(Staff $by, Branch $branch, Money $amount, string $reference, ?string $note = null): self
    {
        if (trim($reference) === '') {
            throw CashHandoverRefused::bankedNeedsAReference();
        }

        return self::record($by, $branch, $amount, CashHandoverKind::Banked, null, trim($reference), $note);
    }

    /**
     * The person it was handed to confirms they got it, once.
     *
     * @throws CashHandoverRefused
     */
    public function confirm(Staff $by): void
    {
        if ($this->kind !== CashHandoverKind::ToStaff || $this->to_staff_id !== $by->getKey()) {
            throw CashHandoverRefused::notTheirsToConfirm();
        }

        DB::transaction(function () use ($by): void {
            $settled = $this->newQueryWithoutScopes()->whereKey($this->getKey())
                ->whereNull('confirmed_at')->whereNull('cancelled_at')
                ->update(['confirmed_at' => CarbonImmutable::now()]) !== 1;

            if ($settled) {
                throw CashHandoverRefused::alreadySettled();
            }

            $this->refresh();
            Activity::record(ActivityAction::CashHandoverConfirmed, $this, $by, $this->branch_id, $this->logDetails());
        });
    }

    /**
     * Cancel it, recorded by mistake: the giver, or an owner or manager,
     * while it isn't confirmed or counted. It no longer comes off the count.
     *
     * @throws CashHandoverRefused
     */
    public function cancel(Staff $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw CashHandoverRefused::noReason();
        }

        DB::transaction(function () use ($by, $reason): void {
            $settled = $this->newQueryWithoutScopes()->whereKey($this->getKey())
                ->whereNull('confirmed_at')->whereNull('cancelled_at')->whereNull('cash_count_id')
                ->update(['cancelled_at' => CarbonImmutable::now(), 'cancelled_by_staff_id' => $by->getKey(), 'cancel_reason' => trim($reason)]) !== 1;

            if ($settled) {
                throw CashHandoverRefused::alreadySettled();
            }

            $this->refresh();
            Activity::record(ActivityAction::CashHandoverCancelled, $this, $by, $this->branch_id, [...$this->logDetails(), 'reason' => trim($reason)]);
        });
    }

    /**
     * Flag a person's handover not confirmed within a day, once (ADR 0070).
     * Returns whether this call flagged it.
     */
    public function flagUnconfirmed(): bool
    {
        return DB::transaction(function (): bool {
            $flagged = $this->newQueryWithoutScopes()->whereKey($this->getKey())
                ->where('kind', CashHandoverKind::ToStaff)
                ->whereNull('confirmed_at')->whereNull('cancelled_at')->whereNull('flagged_unconfirmed_at')
                ->where('handed_at', '<=', CarbonImmutable::now()->subHours(self::CONFIRM_WITHIN_HOURS))
                ->update(['flagged_unconfirmed_at' => CarbonImmutable::now()]) === 1;

            if ($flagged) {
                $this->refresh();
                Activity::record(ActivityAction::CashHandoverUnconfirmed, $this, null, $this->branch_id, $this->logDetails());
            }

            return $flagged;
        });
    }

    public function status(): CashHandoverStatus
    {
        return match (true) {
            $this->cancelled_at !== null => CashHandoverStatus::Cancelled,
            $this->kind === CashHandoverKind::Banked => CashHandoverStatus::Banked,
            $this->confirmed_at !== null => CashHandoverStatus::Confirmed,
            default => CashHandoverStatus::Waiting,
        };
    }

    /**
     * Handovers the staff member sees: owners and accountants every one,
     * managers their branches' and those to them, everyone else the ones
     * they gave or were given.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $query->where(function (Builder $query) use ($staff): void {
            $query->where('staff_id', $staff->getKey())->orWhere('to_staff_id', $staff->getKey());

            if (in_array($staff->role, [StaffRole::Owner, StaffRole::Accountant], true)) {
                $query->orWhereNotNull('id');
            } elseif ($staff->role === StaffRole::Manager) {
                $branchIds = $staff->limitedToBranchIds();
                $branchIds === null ? $query->orWhereNotNull('id') : $query->orWhereIn('branch_id', $branchIds);
            }
        });
    }

    /**
     * Those still coming off a count: not cancelled, not yet counted.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function uncounted(Builder $query): void
    {
        $query->whereNull('cancelled_at')->whereNull('cash_count_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function toStaff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'to_staff_id')->withTrashed();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => CashHandoverKind::class,
            'amount' => AsMoney::class.':amount_minor,currency',
            'handed_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'flagged_unconfirmed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @throws CashHandoverRefused
     */
    private static function record(Staff $by, Branch $branch, Money $amount, CashHandoverKind $kind, ?Staff $to, ?string $reference, ?string $note): self
    {
        if (! $amount->isPositive()) {
            throw CashHandoverRefused::nothingHandedOver();
        }

        if (! $by->worksAt($branch)) {
            throw CashHandoverRefused::notTheirBranch();
        }

        return DB::transaction(function () use ($by, $branch, $amount, $kind, $to, $reference, $note): self {
            $handover = new self;
            $handover->forceFill([
                'organization_id' => $by->organization_id,
                'branch_id' => $branch->getKey(),
                'staff_id' => $by->getKey(),
                'kind' => $kind,
                'amount' => $amount,
                'to_staff_id' => $to?->getKey(),
                'bank_reference' => $reference,
                'note' => blank($note) ? null : trim((string) $note),
                'handed_at' => CarbonImmutable::now(),
            ])->save();

            Activity::record($kind === CashHandoverKind::Banked ? ActivityAction::CashBanked : ActivityAction::CashHandedOver, $handover, $by, $branch->getKey(), $handover->logDetails());

            if ($kind === CashHandoverKind::ToStaff) {
                CashHandedOver::dispatch($handover);
            }

            return $handover;
        });
    }

    /**
     * @return array<string, scalar|Money|null>
     */
    private function logDetails(): array
    {
        return [
            'amount' => $this->amount,
            'from' => (string) $this->staff()->first()?->user?->name,
            'to' => $this->kind === CashHandoverKind::ToStaff ? (string) $this->toStaff()->first()?->user?->name : null,
            'reference' => $this->bank_reference,
            'note' => $this->note,
        ];
    }
}
