<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Models;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shifts\Exceptions\ClockInRefused;
use App\Domains\Shifts\Policies\ClockInPolicy;
use App\Domains\Shifts\Rota;
use Carbon\CarbonImmutable;
use Database\Factories\ClockInFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * When a staff member came to a branch and went again (ADR 0079), several a
 * day if they go out between. They clock in and out themselves, with the code
 * a screen at the branch shows, or an owner or manager records or corrects it
 * with a reason, and the times before are kept (ClockInChange). It names no
 * shift: which one it was for follows from the times (ShiftStandings), so the
 * rota can still change after someone clocked in.
 *
 * @property int $id
 * @property int $staff_id
 * @property int $branch_id
 * @property CarbonImmutable $clocked_in_at
 * @property CarbonImmutable|null $clocked_out_at
 * @property int|null $recorded_by_staff_id
 * @property CarbonImmutable|null $closed_for_them_at
 * @property CarbonImmutable|null $removed_at
 */
#[UseFactory(ClockInFactory::class)]
#[UsePolicy(ClockInPolicy::class)]
class ClockIn extends Model
{
    /** @use HasFactory<ClockInFactory> */
    use BelongsToOrganization, HasFactory;

    /** How many wrong codes someone may type before waiting. */
    public const WRONG_CODES = 5;

    /** How many minutes they then wait. */
    public const WAIT_MINUTES = 10;

    /** How long before a shift someone who clocks in has come for it. */
    public const HOURS_BEFORE_A_SHIFT = 2;

    /** How long after their shift someone still in has forgotten to clock out. */
    public const FORGOTTEN_AFTER_HOURS = 2;

    /** ... and after clocking in, when it was for no shift. */
    public const FORGOTTEN_WITHOUT_A_SHIFT_AFTER_HOURS = 16;

    /** How many days back a time can still be recorded or corrected. */
    public const DAYS_BACK = 62;

    /**
     * Clock the staff member in at the branch, with the code its screen shows.
     *
     * @throws ClockInRefused
     * @throws NotInPackage when the gym's platform plan doesn't include shifts; clocking out always works
     */
    public static function in(Staff $staff, Branch $branch, string $code, CarbonImmutable $now): self
    {
        app(Packages::class)->require(Feature::Shifts);

        if (! $staff->worksAt($branch)) {
            throw ClockInRefused::notAtTheirBranch();
        }

        self::check($staff, $branch, $code, $now);

        return DB::transaction(function () use ($staff, $branch, $now): self {
            Rota::lock($staff);

            if (static::openOf($staff) !== null) {
                throw ClockInRefused::alreadyIn();
            }

            $clockIn = new self;
            $clockIn->forceFill([
                'organization_id' => $staff->organization_id,
                'staff_id' => $staff->id,
                'branch_id' => $branch->id,
                'clocked_in_at' => $now->utc(),
            ])->save();

            return $clockIn;
        });
    }

    /**
     * Clock the staff member out, with the code of the branch they are in at.
     *
     * @throws ClockInRefused
     */
    public static function out(Staff $staff, string $code, CarbonImmutable $now): self
    {
        $open = static::openOf($staff) ?? throw ClockInRefused::notIn();

        self::check($staff, $open->branch()->firstOrFail(), $code, $now);

        return DB::transaction(function () use ($staff, $now): self {
            Rota::lock($staff);
            $open = static::openOf($staff) ?? throw ClockInRefused::notIn();
            $open->forceFill(['clocked_out_at' => $now->utc()])->save();

            return $open;
        });
    }

    /**
     * What a list of them can be narrowed to; those removed only when asked
     * for.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function narrowedTo(Builder $query, ?string $status): void
    {
        match ($status) {
            'to_check' => $query->counted()->whereNotNull('closed_for_them_at'),
            'in' => $query->counted()->whereNull('clocked_out_at'),
            'by_hand' => $query->counted()->whereHas('changes'),
            'removed' => $query->whereNotNull('removed_at'),
            default => $query->counted(),
        };
    }

    /**
     * The clock-in the staff member hasn't clocked out of, if any.
     */
    public static function openOf(Staff $staff): ?self
    {
        return static::query()->where('staff_id', $staff->id)->counted()->whereNull('clocked_out_at')->first();
    }

    /**
     * Record when a staff member came and went, or came and is still here, as
     * an owner or manager does when the code couldn't be used or was forgotten.
     *
     * @throws ClockInRefused
     */
    public static function record(Staff $staff, Branch $branch, CarbonImmutable $inAt, ?CarbonImmutable $outAt, string $reason, Staff $by, CarbonImmutable $now): self
    {
        return DB::transaction(function () use ($staff, $branch, $inAt, $outAt, $reason, $by, $now): self {
            Rota::lock($staff);

            $refusal = $staff->worksAt($branch) ? static::refusalOfTimes($staff, $inAt, $outAt, $now) : ClockInRefused::notAtTheirBranch();

            if ($refusal !== null) {
                throw $refusal;
            }

            $clockIn = new self;
            $clockIn->forceFill([
                'organization_id' => $staff->organization_id,
                'staff_id' => $staff->id,
                'branch_id' => $branch->id,
                'clocked_in_at' => $inAt->utc(),
                'clocked_out_at' => $outAt?->utc(),
                'recorded_by_staff_id' => $by->id,
            ])->save();
            $clockIn->keepChange(null, null, $inAt, $outAt, $reason, $by);

            return $clockIn;
        });
    }

    /**
     * Correct the times. It is then checked, if they had forgotten to clock
     * out.
     *
     * @throws ClockInRefused
     */
    public function correct(CarbonImmutable $inAt, ?CarbonImmutable $outAt, string $reason, Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($inAt, $outAt, $reason, $by, $now): void {
            $staff = Rota::lock($this->staff()->firstOrFail());
            $this->refresh();

            $refusal = $this->removed_at !== null ? ClockInRefused::removed() : static::refusalOfTimes($staff, $inAt, $outAt, $now, $this);

            if ($refusal !== null) {
                throw $refusal;
            }

            $this->keepChange($this->clocked_in_at, $this->clocked_out_at, $inAt, $outAt, $reason, $by);
            $this->forceFill(['clocked_in_at' => $inAt->utc(), 'clocked_out_at' => $outAt?->utc(), 'closed_for_them_at' => null])->save();
        });
    }

    /**
     * Remove one made by mistake: it counts nowhere, and stays on record.
     *
     * @throws ClockInRefused
     */
    public function remove(string $reason, Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($reason, $by, $now): void {
            Rota::lock($this->staff()->firstOrFail());
            $this->refresh();

            if ($this->removed_at !== null) {
                throw ClockInRefused::removed();
            }

            $this->keepChange($this->clocked_in_at, $this->clocked_out_at, null, null, $reason, $by);
            $this->forceFill(['removed_at' => $now->utc()])->save();
        });
    }

    /**
     * Close it for someone who forgot to clock out, at the time given, for a
     * manager to check.
     */
    public function closeForThem(CarbonImmutable $outAt, CarbonImmutable $now): void
    {
        $this->forceFill(['clocked_out_at' => $outAt->max($this->clocked_in_at)->utc(), 'closed_for_them_at' => $now->utc()])->save();
    }

    /**
     * Close it when they forgot to clock out: at the end of the shift it was
     * for, two hours after, or with no hours at all when it was for none.
     */
    public function closeIfForgotten(CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($now): bool {
            Rota::lock($this->staff()->firstOrFail());
            $this->refresh();

            if ($this->clocked_out_at !== null || $this->removed_at !== null) {
                return false;
            }

            $shiftEnds = $this->endOfItsShifts();
            $forgottenAt = $shiftEnds === null
                ? $this->clocked_in_at->addHours(self::FORGOTTEN_WITHOUT_A_SHIFT_AFTER_HOURS)
                : $shiftEnds->addHours(self::FORGOTTEN_AFTER_HOURS);

            if ($now->lessThan($forgottenAt)) {
                return false;
            }

            $this->closeForThem($shiftEnds ?? $this->clocked_in_at, $now);

            return true;
        });
    }

    /**
     * When the shift they came for ends, or the last of several that follow
     * one another, as nobody clocks out between those. Null when it was for
     * none.
     */
    private function endOfItsShifts(): ?CarbonImmutable
    {
        $shifts = Shift::query()
            ->where('staff_id', $this->staff_id)
            ->where('branch_id', $this->branch_id)
            ->onTheRota()
            ->where('ends_at', '>', $this->clocked_in_at->utc())
            ->where('starts_at', '<', $this->clocked_in_at->addDay()->utc())
            ->orderBy('starts_at')
            ->get();
        $end = null;

        foreach ($shifts as $shift) {
            if ($shift->starts_at->greaterThan(($end ?? $this->clocked_in_at)->addHours(self::HOURS_BEFORE_A_SHIFT))) {
                break;
            }

            $end = $shift->ends_at;
        }

        return $end;
    }

    /**
     * How long they were in, in whole minutes; none while they still are.
     */
    public function minutes(): int
    {
        return $this->clocked_out_at === null ? 0 : (int) $this->clocked_in_at->diffInMinutes($this->clocked_out_at);
    }

    public function isToCheck(): bool
    {
        return $this->closed_for_them_at !== null;
    }

    /**
     * Why someone can't have been in at the times, or null when they can.
     */
    public static function refusalOfTimes(Staff $staff, CarbonImmutable $inAt, ?CarbonImmutable $outAt, CarbonImmutable $now, ?self $except = null): ?ClockInRefused
    {
        return match (true) {
            $inAt->greaterThan($now) => ClockInRefused::inTheFuture('clocked_in_at'),
            $outAt !== null && $outAt->greaterThan($now) => ClockInRefused::inTheFuture('clocked_out_at'),
            $outAt !== null && $outAt->lessThanOrEqualTo($inAt) => ClockInRefused::outOfOrder(),
            ($outAt ?? $now)->greaterThan($inAt->addDay()) => ClockInRefused::tooLong(),
            $inAt->lessThan($now->subDays(self::DAYS_BACK)) => ClockInRefused::tooLongAgo(self::DAYS_BACK),
            static::query()->where('staff_id', $staff->id)->counted()->during($inAt, $outAt)->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except?->id))->exists() => ClockInRefused::overlapsAnother(),
            default => null,
        };
    }

    /**
     * Someone who types too many wrong codes waits, so none can be guessed.
     */
    private static function check(Staff $staff, Branch $branch, string $code, CarbonImmutable $now): void
    {
        $key = "clock-in-code:{$staff->id}";

        if (RateLimiter::tooManyAttempts($key, self::WRONG_CODES)) {
            throw ClockInRefused::tooManyWrongCodes((int) ceil(RateLimiter::availableIn($key) / 60));
        }

        if (! ClockInScreen::query()->working()->where('branch_id', $branch->id)->exists()) {
            throw ClockInRefused::noScreen((string) $branch->name);
        }

        // Counted before the code is looked at, so tries sent at once can't slip past.
        $tries = RateLimiter::hit($key, self::WAIT_MINUTES * 60);

        if ($tries > self::WRONG_CODES) {
            throw ClockInRefused::tooManyWrongCodes(self::WAIT_MINUTES);
        }

        if (! ClockInScreen::anyShows($branch, trim($code), $now)) {
            throw ClockInRefused::wrongCode((string) $branch->name);
        }

        RateLimiter::clear($key);
    }

    private function keepChange(?CarbonImmutable $wasInAt, ?CarbonImmutable $wasOutAt, ?CarbonImmutable $inAt, ?CarbonImmutable $outAt, string $reason, Staff $by): void
    {
        $change = new ClockInChange;
        $change->forceFill([
            'organization_id' => $this->organization_id,
            'clock_in_id' => $this->id,
            'changed_by_staff_id' => $by->id,
            'reason' => trim($reason),
            'was_in_at' => $wasInAt?->utc(),
            'was_out_at' => $wasOutAt?->utc(),
            'in_at' => $inAt?->utc(),
            'out_at' => $outAt?->utc(),
        ])->save();
    }

    /**
     * Those not removed.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function counted(Builder $query): void
    {
        $query->whereNull('removed_at');
    }

    /**
     * Those sharing time with the moments; without an end, from the first on.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function during(Builder $query, CarbonImmutable $from, ?CarbonImmutable $until): void
    {
        $query
            ->where(fn (Builder $query) => $query->whereNull('clocked_out_at')->orWhere('clocked_out_at', '>', $from->utc()))
            ->when($until !== null, fn (Builder $query) => $query->where('clocked_in_at', '<', $until?->utc()));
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

    /** @return BelongsTo<Staff, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'recorded_by_staff_id')->withTrashed();
    }

    /** @return HasMany<ClockInChange, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(ClockInChange::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'staff_id' => 'integer',
            'branch_id' => 'integer',
            'recorded_by_staff_id' => 'integer',
            'clocked_in_at' => 'immutable_datetime',
            'clocked_out_at' => 'immutable_datetime',
            'closed_for_them_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
        ];
    }
}
