<?php

declare(strict_types=1);

namespace App\Domains\Activity\Models;

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Policies\ActivityRecordPolicy;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * One thing done with a gym's money, by whom, where and when, and what
 * changed (ADR 0046). Written only by Activity::record(), in the same
 * transaction as the action, and never changed or deleted.
 *
 * @property int|null $branch_id
 * @property int|null $staff_id
 * @property int|null $member_id the member the line names (ADR 0088)
 * @property-read string|null $member_name
 * @property ActivityAction $action
 * @property string $subject_type
 * @property int $subject_id
 * @property array<string, scalar|null> $details
 * @property bool $flagged
 * @property CarbonImmutable $occurred_at
 * @property-read Staff|null $staff
 * @property-read Branch|null $branch
 */
#[UsePolicy(ActivityRecordPolicy::class)]
class ActivityRecord extends Model
{
    use BelongsToOrganization;

    public $timestamps = false;

    protected static function booted(): void
    {
        // The member's name as it is now, for the line. In every query, so no list looks it up row by row.
        static::addGlobalScope('member_name', function (Builder $query): void {
            if ($query->getQuery()->columns === null) {
                $query->select('activity_records.*');
            }

            $query->selectSub('SELECT full_name FROM members WHERE members.id = activity_records.member_id', 'member_name');
        });
        static::updating(fn (): never => throw new LogicException('Activity records are never changed.'));
        static::deleting(fn (): never => throw new LogicException('Activity records are never deleted.'));
    }

    /**
     * The details with the name of the member the line is about, as it is now.
     *
     * @return array<string, scalar|null>
     */
    public function detailsWithMember(): array
    {
        return $this->member_name === null ? $this->details : [...$this->details, 'member' => $this->member_name];
    }

    /**
     * What was done to one record, newest first.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function about(Builder $query, Model $subject): void
    {
        $query->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->latest('occurred_at')
            ->latest('id');
    }

    /**
     * What a staff member limited to some branches may see: those branches'
     * records and the gym-wide ones, such as plan prices.
     *
     * @param  Builder<self>  $query
     * @param  list<int>|null  $branchIds  null for every branch
     */
    #[Scope]
    protected function seenAtBranches(Builder $query, ?array $branchIds): void
    {
        if ($branchIds !== null) {
            $query->where(fn (Builder $query) => $query->whereNull('branch_id')->orWhereIn('branch_id', $branchIds));
        }
    }

    /**
     * What the staff member may see of the log, whichever branches they look
     * at: managers don't see what the whole gym spent, as they don't see
     * those expenses (ADR 0047), nor anything of staff pay (ADR 0080).
     * Accountants limited to some branches see only what they did themselves
     * with staff pay, and a platform support visit sees none of it.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        if (! in_array($staff->role, [StaffRole::Owner, StaffRole::Accountant], true)) {
            $query->where(fn (Builder $query) => $query->whereNotNull('branch_id')->orWhereNotIn('action', self::valuesOf(ActivityAction::aboutExpenses())));
        }

        if (! self::showsStaffPayTo($staff)) {
            $query->where(fn (Builder $query) => $query
                ->whereNotIn('action', self::valuesOf(ActivityAction::aboutStaffPay()))
                ->when($staff->exists && $staff->role === StaffRole::Accountant, fn (Builder $query) => $query->orWhere('staff_id', $staff->getKey())));
        }
    }

    /**
     * Whether everything about staff pay in the log is the staff member's to
     * see: owners, and accountants at every branch. The owner a support visit
     * acts as is never a saved staff record (ADR 0048).
     */
    public static function showsStaffPayTo(Staff $staff): bool
    {
        return $staff->exists && ($staff->role === StaffRole::Owner || ($staff->role === StaffRole::Accountant && $staff->works_at_all_branches));
    }

    /**
     * @param  list<ActivityAction>  $actions
     * @return list<string>
     */
    private static function valuesOf(array $actions): array
    {
        return array_map(fn (ActivityAction $action): string => $action->value, $actions);
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'staff_id' => 'integer',
            'member_id' => 'integer',
            'action' => ActivityAction::class,
            'subject_id' => 'integer',
            'details' => 'array',
            'flagged' => 'boolean',
            'occurred_at' => 'immutable_datetime',
        ];
    }
}
