<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Policies\RepeatingInvoicePolicy;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\Repeats\Repetition;
use Carbon\CarbonImmutable;
use Database\Factories\RepeatingInvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * An invoice raised to a member again and again (ADR 0072), monthly or
 * weekly, such as a locker for a month. Each run is raised at its time as an
 * ordinary invoice through Invoice::raise(), by the staff member who set it
 * up, due so many days later. Its lines are kept as they were set up. A run
 * missed while the gym was paused is not made up, and it stops by itself
 * when the member is archived or being erased, or the staff member no
 * longer works at the branch.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $member_id
 * @property int $branch_id
 * @property int $created_by_staff_id
 * @property list<array{description: string, quantity: int, unit_price_minor: int, charge_id: int|null}> $lines
 * @property Money $total
 * @property int $due_after_days
 * @property string|null $note
 * @property string $frequency
 * @property int $day
 * @property string $time
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property CarbonImmutable|null $next_run_at
 * @property CarbonImmutable|null $stopped_at
 * @property string|null $stop_reason
 */
#[UseFactory(RepeatingInvoiceFactory::class)]
#[UsePolicy(RepeatingInvoicePolicy::class)]
class RepeatingInvoice extends Model
{
    /** @use HasFactory<RepeatingInvoiceFactory> */
    use BelongsToOrganization, HasFactory;

    /** The time of day each run is raised, where the gym is. */
    public const RAISED_AT = '08:00';

    /** Days to pay each run unless staff say otherwise. */
    public const DUE_AFTER_DAYS = 7;

    public const MOST_DUE_AFTER_DAYS = 60;

    /** A run this late (the scheduler was down) is still raised; later ones, missed while the gym was paused, are skipped. */
    public const LATE_HOURS = 6;

    /**
     * Start raising the invoice to the member at the branch. The lines are
     * refused as Invoice::raise() refuses them.
     *
     * @param  list<array{description: string, quantity: int, unit_price: Money, charge_id?: int|null}>  $lines
     *
     * @throws InvoiceRefused
     */
    public static function start(Staff $by, Member $member, Branch $branch, array $lines, Repetition $repetition, int $dueAfterDays = self::DUE_AFTER_DAYS, ?string $note = null): self
    {
        $refusal = match (true) {
            $member->trashed() => InvoiceRefused::memberArchived(),
            ! $by->worksAt($branch) => InvoiceRefused::notTheirBranch(),
            $lines === [] => InvoiceRefused::noLines(),
            default => Invoice::refusalOfLines($lines),
        };

        if ($refusal !== null) {
            throw $refusal;
        }

        return DB::transaction(function () use ($by, $member, $branch, $lines, $repetition, $dueAfterDays, $note): self {
            $repeating = new self;
            $repeating->forceFill([
                'organization_id' => $by->organization_id,
                'member_id' => $member->getKey(),
                'branch_id' => $branch->getKey(),
                'created_by_staff_id' => $by->getKey(),
                ...self::columnsOfLines($lines),
                'due_after_days' => max(0, min(self::MOST_DUE_AFTER_DAYS, $dueAfterDays)),
                'note' => filled($note) ? trim((string) $note) : null,
                ...$repetition->toArray(),
                'next_run_at' => $repetition->nextAfter(CarbonImmutable::now()->subMinute()),
            ])->save();

            Activity::record(ActivityAction::RepeatingInvoiceStarted, $repeating, $by, $branch->getKey(), $repeating->logDetails());

            return $repeating;
        });
    }

    /**
     * Change its lines, when it repeats, the days to pay or the note; the
     * invoices already raised keep theirs.
     *
     * @param  array{lines?: list<array{description: string, quantity: int, unit_price: Money, charge_id?: int|null}>, repetition?: Repetition, due_after_days?: int, note?: string|null}  $changes
     *
     * @throws InvoiceRefused
     */
    public function change(Staff $by, array $changes): void
    {
        if (isset($changes['lines'])) {
            $refusal = $changes['lines'] === [] ? InvoiceRefused::noLines() : Invoice::refusalOfLines($changes['lines']);

            if ($refusal !== null) {
                throw $refusal;
            }
        }

        DB::transaction(function () use ($by, $changes): void {
            $values = isset($changes['lines']) ? self::columnsOfLines($changes['lines']) : [];

            if (isset($changes['due_after_days'])) {
                $values['due_after_days'] = max(0, min(self::MOST_DUE_AFTER_DAYS, $changes['due_after_days']));
            }

            if (array_key_exists('note', $changes)) {
                $values['note'] = filled($changes['note']) ? trim((string) $changes['note']) : null;
            }

            if (isset($changes['repetition']) && $this->stopped_at === null) {
                $values = [...$values, ...$changes['repetition']->toArray(), 'next_run_at' => $changes['repetition']->nextAfter(CarbonImmutable::now())];
            }

            $this->forceFill($values)->save();

            Activity::record(ActivityAction::RepeatingInvoiceChanged, $this, $by, $this->branch_id, $this->logDetails());
        });
    }

    /**
     * Stop it: no more invoices. Those raised stay. Stopped by a staff
     * member, or by itself (no staff member) with the reason why.
     */
    public function stop(?Staff $by, ?string $reason = null): void
    {
        if ($this->stopped_at !== null) {
            return;
        }

        DB::transaction(function () use ($by, $reason): void {
            $this->forceFill(['stopped_at' => CarbonImmutable::now(), 'next_run_at' => null, 'stop_reason' => filled($reason) ? trim((string) $reason) : null])->save();

            Activity::record(ActivityAction::RepeatingInvoiceStopped, $this, $by, $this->branch_id, [...$this->logDetails(), 'reason' => (string) $this->stop_reason]);
        });
    }

    /**
     * Raise the runs whose time has come, at the gym. Returns how many were
     * raised: none while its platform plan doesn't include invoices (ADR
     * 0081), and those missed then are skipped, as when it was paused.
     */
    public static function raiseDue(Organization $gym): int
    {
        if (! app(Packages::class)->includes(Feature::Invoices, $gym)) {
            return 0;
        }

        $raised = 0;

        self::query()->running()
            ->where('organization_id', $gym->id)
            ->where('next_run_at', '<=', CarbonImmutable::now())
            ->orderBy('id')
            ->each(function (self $repeating) use (&$raised): void {
                $raised += $repeating->raiseNextRun() === null ? 0 : 1;
            });

        return $raised;
    }

    /**
     * Raise the run whose time has come, once. A run more than a few hours
     * late (the gym was paused) is skipped for the next one. A member
     * archived or being erased, or a staff member gone from the branch,
     * stops it.
     */
    public function raiseNextRun(): ?Invoice
    {
        $now = CarbonImmutable::now();
        $runAt = $this->next_run_at;

        if ($this->stopped_at !== null || $runAt === null || $runAt->greaterThan($now)) {
            return null;
        }

        $member = Member::query()->withTrashed()->findOrFail($this->member_id);
        $staff = Staff::query()->withTrashed()->findOrFail($this->created_by_staff_id);
        $branch = Branch::query()->findOrFail($this->branch_id);
        $reasonToStop = match (true) {
            $member->trashed() || $member->isBeingErased() => 'The member is archived.',
            $staff->trashed() || ! $staff->worksAt($branch) => 'Who set it up no longer works at the branch.',
            default => null,
        };

        if ($reasonToStop !== null) {
            $this->stop(null, $reasonToStop);

            return null;
        }

        return DB::transaction(function () use ($runAt, $now, $member, $staff, $branch): ?Invoice {
            $claimed = $this->newQueryWithoutScopes()
                ->whereKey($this->id)
                ->where('next_run_at', $runAt)
                ->update(['next_run_at' => $this->repetition()->nextAfter($now)]) === 1;
            $this->refresh();

            if (! $claimed || $runAt->lessThan($now->subHours(self::LATE_HOURS))) {
                return null;
            }

            $today = Organization::query()->findOrFail($this->organization_id)->today();

            return Invoice::raise($staff, $member, $branch, $this->invoiceLines(), $today->addDays($this->due_after_days), $this->note, $this);
        });
    }

    /**
     * The lines as Invoice::raise() takes them.
     *
     * @return list<array{description: string, quantity: int, unit_price: Money, charge_id: int|null}>
     */
    public function invoiceLines(): array
    {
        return array_map(fn (array $line): array => [
            'description' => $line['description'],
            'quantity' => $line['quantity'],
            'unit_price' => Money::ofMinor($line['unit_price_minor'], $this->total->currency),
            'charge_id' => $line['charge_id'],
        ], $this->lines);
    }

    public function repetition(): Repetition
    {
        return new Repetition(
            $this->frequency,
            $this->day,
            $this->time,
            Organization::query()->findOrFail($this->organization_id)->timezone,
            $this->starts_on->toDateString(),
            $this->ends_on?->toDateString(),
        );
    }

    /**
     * Repeating invoices not stopped.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function running(Builder $query): void
    {
        $query->whereNull('stopped_at');
    }

    /**
     * Repeating invoices the staff member may see: at their branches.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $branchIds = $staff->limitedToBranchIds();
        $query->when($branchIds !== null, fn (Builder $query): Builder => $query->whereIn('branch_id', (array) $branchIds));
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'created_by_staff_id')->withTrashed();
    }

    /**
     * The invoices it raised.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lines' => 'array',
            'total' => AsMoney::class.':total_minor,currency',
            'due_after_days' => 'integer',
            'day' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'next_run_at' => 'immutable_datetime',
            'stopped_at' => 'immutable_datetime',
        ];
    }

    /**
     * What the money log keeps of it.
     *
     * @return array<string, mixed>
     */
    private function logDetails(): array
    {
        return [
            'member' => (string) Member::query()->withTrashed()->whereKey($this->member_id)->value('full_name'),
            'total' => $this->total,
            'frequency' => $this->frequency,
            'day' => $this->day,
        ];
    }

    /**
     * @param  list<array{description: string, quantity: int, unit_price: Money, charge_id?: int|null}>  $lines
     * @return array{lines: list<array{description: string, quantity: int, unit_price_minor: int, charge_id: int|null}>, total: Money}
     */
    private static function columnsOfLines(array $lines): array
    {
        $total = array_reduce($lines, fn (Money $sum, array $line): Money => $sum->add($line['unit_price']->multiply($line['quantity'])), Money::zero());

        return [
            'lines' => array_map(fn (array $line): array => [
                'description' => trim($line['description']),
                'quantity' => $line['quantity'],
                'unit_price_minor' => $line['unit_price']->minor,
                'charge_id' => $line['charge_id'] ?? null,
            ], $lines),
            'total' => $total,
        ];
    }
}
