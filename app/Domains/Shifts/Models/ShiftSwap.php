<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Models;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shifts\Enums\SwapStatus;
use App\Domains\Shifts\Events\SwapMoved;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Policies\ShiftSwapPolicy;
use App\Domains\Shifts\Rota;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A shift a staff member asks a colleague to take, or to exchange for one of
 * the colleague's, or offers to everyone who could take it (ADR 0085). The colleague agrees first, then an owner or
 * manager approves, and only then does the rota change. What the rota allows
 * is checked each time, as it can change in between; one whose shift
 * started, moved or went before that has lapsed.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $staff_id
 * @property int|null $colleague_staff_id
 * @property bool $is_for_everyone
 * @property int|null $shift_id none once the shift is gone
 * @property int $branch_id
 * @property CarbonImmutable $day
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property int|null $back_shift_id
 * @property int|null $back_branch_id
 * @property CarbonImmutable|null $back_day
 * @property CarbonImmutable|null $back_starts_at
 * @property CarbonImmutable|null $back_ends_at
 * @property string|null $note
 * @property SwapStatus $status
 * @property CarbonImmutable|null $accepted_at
 * @property int|null $answered_by_staff_id
 * @property CarbonImmutable|null $answered_at
 * @property string|null $answer_note
 */
#[UsePolicy(ShiftSwapPolicy::class)]
class ShiftSwap extends Model
{
    use BelongsToOrganization;

    /**
     * Ask the colleague to take the shift, or to exchange it for theirs.
     *
     * @throws ShiftRefused
     */
    public static function ask(Shift $shift, Staff $colleague, ?Shift $back, ?string $note, CarbonImmutable $now): self
    {
        return DB::transaction(function () use ($shift, $colleague, $back, $note, $now): self {
            self::lockPeople($shift->staff_id, $colleague->id);
            $shift = Shift::query()->find($shift->id);
            $back = $back === null ? null : Shift::query()->find($back->id) ?? throw ShiftRefused::swapShiftGone();
            $refusal = self::refusalToSwap($shift, $colleague->refresh(), $back, $now) ?? self::refusalOfAnother($shift, $back, $now);

            if ($shift === null || $refusal !== null) {
                throw $refusal ?? ShiftRefused::swapShiftGone();
            }

            return self::start($shift, $colleague, $back, $note);
        });
    }

    /**
     * Offer the shift to every colleague who could take it: the first to
     * agree gets it, once it is approved.
     *
     * @throws ShiftRefused
     */
    public static function offer(Shift $shift, ?string $note, CarbonImmutable $now): self
    {
        return DB::transaction(function () use ($shift, $note, $now): self {
            self::lockPeople($shift->staff_id, null);
            $shift = Shift::query()->find($shift->id);

            if ($shift === null || ! self::isToCome($shift, $now)) {
                throw ShiftRefused::swapShiftGone();
            }

            $refusal = self::refusalOfAnother($shift, null, $now) ?? (self::whoCouldTake($shift, $now)->isEmpty() ? ShiftRefused::nobodyCouldTakeIt() : null);

            if ($refusal !== null) {
                throw $refusal;
            }

            return self::start($shift, null, null, $note);
        });
    }

    /**
     * Why the two can't swap as the rota is now, or null when they can: the
     * same role, both at the branch, not off and not working then.
     */
    public static function refusalToSwap(?Shift $shift, Staff $colleague, ?Shift $back, CarbonImmutable $now): ?ShiftRefused
    {
        if ($shift === null || ! self::isToCome($shift, $now) || ($back !== null && ! self::isToCome($back, $now))) {
            return ShiftRefused::swapShiftGone();
        }

        $asker = $shift->staff()->firstOrFail();

        return match (true) {
            $asker->role === StaffRole::Trainer => ShiftRefused::trainersKeepTrainerHours(),
            $asker->trashed(), $colleague->trashed() => ShiftRefused::staffArchived(),
            $colleague->is($asker), $colleague->role !== $asker->role => ShiftRefused::swapsAreBetweenColleagues(),
            $back !== null && $back->staff_id !== $colleague->id => ShiftRefused::swapShiftGone(),
            default => self::refusalToTake($shift, $colleague, $back) ?? ($back === null ? null : self::refusalToTake($back, $asker, $shift)),
        };
    }

    /**
     * The colleagues who could take the shift as the rota is now.
     *
     * @return Collection<int, Staff>
     */
    public static function whoCouldTake(Shift $shift, CarbonImmutable $now): Collection
    {
        return self::colleaguesOf($shift)->filter(fn (Staff $colleague): bool => self::refusalToSwap($shift, $colleague, null, $now) === null)->values();
    }

    /**
     * The staff with the same role who work at the shift's branch, by name.
     *
     * @return Collection<int, Staff>
     */
    public static function colleaguesOf(Shift $shift): Collection
    {
        $person = $shift->staff()->firstOrFail();

        if ($person->role === StaffRole::Trainer) {
            return new Collection;
        }

        return Staff::query()->with('user')
            ->whereKeyNot($person->id)
            ->where('role', $person->role)
            ->atAnyOfBranches([$shift->branch_id])
            ->get()->toBase()
            ->sortBy(fn (Staff $staff): string => (string) $staff->user?->name)->values();
    }

    /**
     * The colleague's shifts to come that could be exchanged for the shift.
     *
     * @return Collection<int, Shift>
     */
    public static function exchangesWith(Shift $shift, Staff $colleague, CarbonImmutable $now): Collection
    {
        $asker = $shift->staff()->firstOrFail();
        $askersBranches = $asker->branchesWorkedAt()->modelKeys();
        $gym = Organization::query()->findOrFail($shift->organization_id);
        $askersDaysOff = Rota::daysOffOf($asker, $gym->today(), Rota::lastDay($gym));
        $toCome = fn (Staff $staff): Collection => Shift::query()->with('branch')->where('staff_id', $staff->id)->onTheRota()->where('ends_at', '>', $now->utc())->orderBy('starts_at')->get()->toBase();
        [$askers, $theirs] = [$toCome($asker), $toCome($colleague)];

        if (! self::isToCome($shift, $now) || Rota::isOff($colleague, $shift->day)) {
            return new Collection;
        }

        return $theirs->filter(fn (Shift $back): bool => ! $back->hasStarted($now)
            && in_array($back->branch_id, $askersBranches, true)
            && ! in_array($back->day->toDateString(), $askersDaysOff, true)
            && ! $theirs->contains(fn (Shift $other): bool => ! $other->is($back) && $other->overlaps($shift->starts_at, $shift->ends_at))
            && ! $askers->contains(fn (Shift $other): bool => ! $other->is($shift) && $other->overlaps($back->starts_at, $back->ends_at)))->values();
    }

    /**
     * The colleague agrees, or the first of everyone it is offered to. It
     * then waits for an owner or manager.
     *
     * @throws ShiftRefused
     */
    public function accept(Staff $by, CarbonImmutable $now): void
    {
        $this->move([SwapStatus::Asked], SwapStatus::Accepted, function () use ($by, $now): array {
            $this->throwUnlessTheyCan($by, $now);

            return ['colleague_staff_id' => $by->id, 'accepted_at' => $now->utc()];
        }, $by);
    }

    /**
     * The colleague doesn't agree, or no longer does while it isn't approved.
     *
     * @throws ShiftRefused
     */
    public function decline(): void
    {
        $this->move(SwapStatus::OPEN, SwapStatus::Declined);
    }

    /**
     * Whoever asked takes it back, while it isn't approved.
     *
     * @throws ShiftRefused
     */
    public function withdraw(): void
    {
        $this->move(SwapStatus::OPEN, SwapStatus::Withdrawn);
    }

    /**
     * Change the rota: each of them works the other's shift.
     *
     * @throws ShiftRefused
     */
    public function approve(Staff $by, CarbonImmutable $now): void
    {
        $this->move([SwapStatus::Accepted], SwapStatus::Approved, function () use ($by, $now): array {
            $colleague = $this->colleague()->firstOrFail();
            $asker = $this->staff()->firstOrFail();

            // Both days are made first, as a changed day is then left alone.
            Rota::make($asker, $now);
            Rota::make($colleague, $now);
            $this->refresh();
            [$shift, $back] = $this->throwUnlessTheyCan($colleague, $now);

            Shift::handOver($back === null ? [[$shift, $colleague]] : [[$shift, $colleague], [$back, $asker]], $by, $now);

            return ['answered_by_staff_id' => $by->id, 'answered_at' => $now->utc()];
        });
    }

    /**
     * @throws ShiftRefused
     */
    public function refuse(?string $note, Staff $by, CarbonImmutable $now): void
    {
        $this->move([SwapStatus::Accepted], SwapStatus::Refused, fn (): array => [
            'answered_by_staff_id' => $by->id,
            'answered_at' => $now->utc(),
            'answer_note' => self::tidy($note),
        ]);
    }

    public function isExchange(): bool
    {
        return $this->back_starts_at !== null;
    }

    /**
     * Where it stands: an open one whose shift started, moved or went has
     * lapsed.
     */
    public function statusOn(CarbonImmutable $now): SwapStatus
    {
        if (! in_array($this->status, SwapStatus::OPEN, true)) {
            return $this->status;
        }

        $stands = $this->shift !== null && self::isToCome($this->shift, $now)
            && (! $this->isExchange() || ($this->backShift !== null && self::isToCome($this->backShift, $now)));

        return $stands ? $this->status : SwapStatus::Lapsed;
    }

    /**
     * Move it on, holding both people's rotas so two can't answer at once.
     *
     * @param  list<SwapStatus>  $from
     * @param  (callable(): array<string, mixed>)|null  $carryOut  what else changes on it
     *
     * @throws ShiftRefused
     */
    private function move(array $from, SwapStatus $to, ?callable $carryOut = null, ?Staff $newColleague = null): void
    {
        DB::transaction(function () use ($from, $to, $carryOut, $newColleague): void {
            self::lockPeople($this->staff_id, $this->colleague_staff_id ?? $newColleague?->id);
            $this->refresh();

            if (! in_array($this->status, $from, true)) {
                throw ShiftRefused::noLongerWaiting();
            }

            $before = $this->status;
            $this->forceFill([...($carryOut === null ? [] : $carryOut()), 'status' => $to])->save();
            // Who took an offer, or answered, may have been looked up before as nobody.
            $this->unsetRelations();

            SwapMoved::dispatch($this, $to, $before);
        });
    }

    /**
     * The shift and the one in return as they are now.
     *
     * @return array{Shift, Shift|null}
     *
     * @throws ShiftRefused when the rota doesn't allow the swap any more
     */
    private function throwUnlessTheyCan(Staff $colleague, CarbonImmutable $now): array
    {
        $shift = $this->shift()->first();
        $back = $this->backShift()->first();

        if ($shift === null || ($this->isExchange() && $back === null)) {
            throw ShiftRefused::swapShiftGone();
        }

        $refusal = self::refusalToSwap($shift, $colleague, $back, $now);

        if ($refusal !== null) {
            throw $refusal;
        }

        return [$shift, $back];
    }

    private static function start(Shift $shift, ?Staff $colleague, ?Shift $back, ?string $note): self
    {
        $swap = new self;
        $swap->forceFill([
            'organization_id' => $shift->organization_id,
            'staff_id' => $shift->staff_id,
            'colleague_staff_id' => $colleague?->id,
            'is_for_everyone' => $colleague === null,
            'shift_id' => $shift->id,
            'branch_id' => $shift->branch_id,
            'day' => $shift->day->toDateString(),
            'starts_at' => $shift->starts_at,
            'ends_at' => $shift->ends_at,
            'back_shift_id' => $back?->id,
            'back_branch_id' => $back?->branch_id,
            'back_day' => $back?->day->toDateString(),
            'back_starts_at' => $back?->starts_at,
            'back_ends_at' => $back?->ends_at,
            'note' => self::tidy($note),
            'status' => SwapStatus::Asked,
        ])->save();

        SwapMoved::dispatch($swap, SwapStatus::Asked, null);

        return $swap;
    }

    /**
     * One shift is in one open swap at a time.
     */
    private static function refusalOfAnother(?Shift $shift, ?Shift $back, CarbonImmutable $now): ?ShiftRefused
    {
        $ids = array_values(array_filter([$shift?->id, $back?->id]));
        $isTaken = self::query()->open($now)
            ->where(fn (Builder $query) => $query->whereIn('shift_id', $ids)->orWhereIn('back_shift_id', $ids))
            ->exists();

        return $isTaken ? ShiftRefused::inAnotherSwap() : null;
    }

    /**
     * Whether someone could work the shift on top of their own, but for the
     * one they would give away.
     */
    private static function refusalToTake(Shift $shift, Staff $taker, ?Shift $givenAway): ?ShiftRefused
    {
        return match (true) {
            ! in_array($shift->branch_id, $taker->branchesWorkedAt()->modelKeys(), true) => ShiftRefused::doesNotWorkThere((string) $taker->user?->name),
            Rota::isOff($taker, $shift->day) => ShiftRefused::isOffThen((string) $taker->user?->name),
            Shift::anotherAt($taker->id, $shift->starts_at, $shift->ends_at, $givenAway === null ? [] : [$givenAway->id]) !== null => ShiftRefused::worksThen((string) $taker->user?->name),
            default => null,
        };
    }

    private static function isToCome(Shift $shift, CarbonImmutable $now): bool
    {
        return $shift->taken_off_at === null && ! $shift->hasStarted($now);
    }

    /**
     * Always in the same order, so two swaps at once don't wait for each
     * other.
     */
    private static function lockPeople(int $staffId, ?int $colleagueId): void
    {
        $ids = array_filter([$staffId, $colleagueId]);
        sort($ids);

        foreach (Staff::query()->withTrashed()->whereKey($ids)->orderBy('id')->get() as $staff) {
            Rota::lock($staff);
        }
    }

    private static function tidy(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : trim($text);
    }

    /**
     * Those waiting for someone whose shifts are still to come.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query, CarbonImmutable $now): void
    {
        $query->whereIn('status', SwapStatus::OPEN)
            ->whereHas('shift', fn (Builder $shift) => $shift->whereNull('taken_off_at')->where('starts_at', '>', $now->utc()))
            ->where(fn (Builder $query) => $query
                ->whereNull('back_starts_at')
                ->orWhereHas('backShift', fn (Builder $shift) => $shift->whereNull('taken_off_at')->where('starts_at', '>', $now->utc())));
    }

    /**
     * Those the staff member asked for, was asked or could take, and for
     * those who approve, the ones their staff agreed on.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff, CarbonImmutable $now): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('staff_id', $staff->id)
            ->orWhere('colleague_staff_id', $staff->id)
            ->orWhere(fn (Builder $query) => $query->offeredTo($staff, $now))
            ->orWhere(fn (Builder $query) => $query->whereNotNull('accepted_at')->betweenStaffOf($staff)));
    }

    /**
     * Shifts offered to everyone that nobody took yet and the staff member
     * could: their role, at a branch they work at, on a day they aren't off
     * and at a time they don't work.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function offeredTo(Builder $query, Staff $staff, CarbonImmutable $now): void
    {
        $query->open($now)
            ->where('status', SwapStatus::Asked)
            ->whereNull('colleague_staff_id')
            ->where('staff_id', '!=', $staff->id)
            ->whereIn('branch_id', $staff->branchesWorkedAt()->modelKeys())
            ->whereHas('staff', fn (Builder $asker) => $asker->where('role', $staff->role))
            ->whereNotExists(Shift::query()->selectRaw('1')->from('shifts as theirs')->withoutGlobalScopes()
                ->whereColumn('theirs.organization_id', 'shift_swaps.organization_id')
                ->where('theirs.staff_id', $staff->id)
                ->whereNull('theirs.taken_off_at')
                ->whereColumn('theirs.starts_at', '<', 'shift_swaps.ends_at')
                ->whereColumn('theirs.ends_at', '>', 'shift_swaps.starts_at'))
            ->whereNotExists(StaffTimeOff::query()->selectRaw('1')->withoutGlobalScopes()
                ->whereColumn('staff_time_off.organization_id', 'shift_swaps.organization_id')
                ->where('staff_time_off.staff_id', $staff->id)
                ->whereColumn('staff_time_off.starts_on', '<=', 'shift_swaps.day')
                ->whereColumn('staff_time_off.ends_on', '>=', 'shift_swaps.day'));
    }

    /**
     * Those waiting for the staff member: as the colleague asked, to take, or
     * to approve.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function waitingFor(Builder $query, Staff $staff, CarbonImmutable $now): void
    {
        $query->open($now)->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('status', SwapStatus::Asked)->where('colleague_staff_id', $staff->id))
            ->orWhere(fn (Builder $query) => $query->offeredTo($staff, $now))
            ->orWhere(fn (Builder $query) => $query->where('status', SwapStatus::Accepted)->betweenStaffOf($staff)));
    }

    /**
     * Those between two people the staff member manages.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function betweenStaffOf(Builder $query, Staff $staff): void
    {
        $query
            ->whereIn('staff_id', Staff::query()->withTrashed()->managedBy($staff)->select('staff.id'))
            ->whereIn('colleague_staff_id', Staff::query()->withTrashed()->managedBy($staff)->select('staff.id'));
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function colleague(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'colleague_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'answered_by_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Shift, $this> */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /** @return BelongsTo<Shift, $this> */
    public function backShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'back_shift_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function backBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'back_branch_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'staff_id' => 'integer',
            'colleague_staff_id' => 'integer',
            'is_for_everyone' => 'boolean',
            'shift_id' => 'integer',
            'branch_id' => 'integer',
            'day' => 'immutable_date',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'back_shift_id' => 'integer',
            'back_branch_id' => 'integer',
            'back_day' => 'immutable_date',
            'back_starts_at' => 'immutable_datetime',
            'back_ends_at' => 'immutable_datetime',
            'status' => SwapStatus::class,
            'accepted_at' => 'immutable_datetime',
            'answered_by_staff_id' => 'integer',
            'answered_at' => 'immutable_datetime',
        ];
    }
}
