<?php

declare(strict_types=1);

namespace App\Domains\Classes\Models;

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Events\ClassPlaceGiven;
use App\Domains\Classes\Events\GroupClassCancelled;
use App\Domains\Classes\Events\GroupClassChanged;
use App\Domains\Classes\Events\GroupClassesNeedATrainer;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Policies\GroupClassPolicy;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\MembershipStatus;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Visits\Visits;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Organizations\Trainers\BusyTime;
use App\Domains\Organizations\Trainers\TrainerCalendar;
use App\Domains\Shared\Dates\ReadableDate;
use Carbon\CarbonImmutable;
use Database\Factories\GroupClassFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * One class on the timetable (ADR 0055): a class type at a branch, at a
 * moment stored in UTC, for so many minutes and places, with an optional
 * room and trainer. Made two weeks ahead from a weekly slot, or added on its
 * own; changed or cancelled on its own, telling its members.
 *
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $booked_count Counted by withPlaceCounts().
 * @property int|null $waiting_count Counted by withPlaceCounts().
 */
#[UseFactory(GroupClassFactory::class)]
#[UsePolicy(GroupClassPolicy::class)]
class GroupClass extends Model
{
    /** @use HasFactory<GroupClassFactory> */
    use BelongsToOrganization, HasFactory;

    /** The lengths a class can be, in minutes. */
    public const LENGTHS = [30, 45, 60, 75, 90, 120];

    /** The most places a class can have. */
    public const MOST_PLACES = 200;

    /**
     * Add a class on its own, not from the weekly timetable.
     *
     * @throws ClassRefused
     */
    public static function addOneOff(ClassType $classType, Branch $branch, ?Staff $trainer, CarbonImmutable $startsAt, int $minutes, int $capacity, ?string $room, CarbonImmutable $now): self
    {
        $refusal = static::refusalToRun($classType, $branch, $trainer, $minutes, $capacity)
            ?? ($startsAt->lessThanOrEqualTo($now) ? ClassRefused::startsInThePast() : null)
            ?? static::refusalOfTheTrainer($trainer, $startsAt, $minutes);

        if ($refusal !== null) {
            throw $refusal;
        }

        $groupClass = new self;
        $groupClass->forceFill([
            'organization_id' => $classType->organization_id,
            'class_type_id' => $classType->id,
            'branch_id' => $branch->id,
            'trainer_staff_id' => $trainer?->id,
            'starts_at' => $startsAt->utc(),
            'minutes' => $minutes,
            'capacity' => $capacity,
            'room' => self::tidy($room),
        ])->save();

        return $groupClass;
    }

    /**
     * Why a class can't be run so, or null when it can: a class type not
     * archived, a trainer (if any) who works at the branch, a length offered,
     * and from 1 to 200 places.
     */
    public static function refusalToRun(ClassType $classType, Branch $branch, ?Staff $trainer, int $minutes, int $capacity): ?ClassRefused
    {
        return match (true) {
            $classType->trashed() => ClassRefused::classTypeArchived(),
            $trainer !== null && ($trainer->role !== StaffRole::Trainer || $trainer->trashed() || ! $trainer->worksAt($branch)) => ClassRefused::notATrainer(),
            ! in_array($minutes, self::LENGTHS, true) => ClassRefused::unknownLength(),
            $capacity < 1 || $capacity > self::MOST_PLACES => ClassRefused::tooManyPlaces(self::MOST_PLACES),
            default => null,
        };
    }

    /**
     * Why the trainer can't teach a class then (ADR 0056), or null when they
     * can, or there is no trainer: not on their time off, nor over one of
     * their personal training sessions or other classes. The things named by
     * key are left out (the class being changed).
     *
     * @param  list<string>  $leavingOut
     */
    public static function refusalOfTheTrainer(?Staff $trainer, CarbonImmutable $startsAt, int $minutes, array $leavingOut = []): ?ClassRefused
    {
        if ($trainer === null) {
            return null;
        }

        $calendar = app(TrainerCalendar::class);
        $timezone = Organization::query()->findOrFail($trainer->organization_id)->timezone;
        $local = $startsAt->setTimezone($timezone);

        if ($calendar->isOff($trainer->id, CarbonImmutable::parse($local->toDateString()))) {
            return ClassRefused::trainerOff(ReadableDate::short($local, app()->getLocale()));
        }

        $clash = $calendar->clashWith($trainer->id, $startsAt, $startsAt->addMinutes($minutes), $leavingOut);

        if ($clash === null) {
            return null;
        }

        $when = ReadableDate::shortWithTime($clash->startsAt->setTimezone($timezone), app()->getLocale());

        return $clash->isAClass() ? ClassRefused::trainerTeachesAnotherClass($when) : ClassRefused::trainerHasASession($when);
    }

    /**
     * Take the trainer off their classes still to come on the days, from the
     * first to the last (the gym's dates), when they are off (ADR 0056). The
     * classes still run; their members aren't told, and the branches'
     * managers are asked to put someone else on.
     *
     * @return Collection<int, self>
     */
    public static function takeTheTrainerOff(int $trainerStaffId, CarbonImmutable $firstDay, CarbonImmutable $lastDay, CarbonImmutable $now): Collection
    {
        $timezone = Organization::query()->findOrFail(Staff::query()->withTrashed()->findOrFail($trainerStaffId)->organization_id)->timezone;
        $from = CarbonImmutable::parse($firstDay->toDateString(), $timezone);
        $from = $from->greaterThan($now) ? $from : $now;

        return DB::transaction(function () use ($trainerStaffId, $from, $lastDay, $timezone): Collection {
            $classes = self::query()
                ->where('trainer_staff_id', $trainerStaffId)
                ->notCancelled()
                ->startingBetween($from, CarbonImmutable::parse($lastDay->addDay()->toDateString(), $timezone))
                ->orderBy('starts_at')
                ->get();

            if ($classes->isNotEmpty()) {
                static::query()->whereKey($classes->modelKeys())->update(['trainer_staff_id' => null]);
                $classes->each(fn (self $groupClass) => $groupClass->setAttribute('trainer_staff_id', null)->syncOriginal());
                GroupClassesNeedATrainer::dispatch($classes, $trainerStaffId);
            }

            return $classes;
        });
    }

    /**
     * Change the class on its own: its trainer, time, length, places or room.
     * Its booked members are told when it moves or its trainer changes. It
     * can't have fewer places than members booked.
     *
     * @throws ClassRefused
     */
    public function change(?Staff $trainer, CarbonImmutable $startsAt, int $minutes, int $capacity, ?string $room, CarbonImmutable $now): void
    {
        $booked = $this->bookedCount();
        $refusal = match (true) {
            $this->cancelled_at !== null => ClassRefused::alreadyCancelled(),
            $this->starts_at->lessThanOrEqualTo($now) => ClassRefused::alreadyStarted(),
            default => static::refusalToRun($this->classType()->withTrashed()->firstOrFail(), $this->branch, $trainer, $minutes, $capacity)
                ?? ($startsAt->lessThanOrEqualTo($now) ? ClassRefused::startsInThePast() : null)
                ?? ($capacity < $booked ? ClassRefused::fewerPlacesThanBooked($booked) : null)
                ?? ($this->trainer_staff_id !== $trainer?->id || ! $this->starts_at->equalTo($startsAt) || $this->minutes !== $minutes
                    ? static::refusalOfTheTrainer($trainer, $startsAt, $minutes, [BusyTime::GROUP_CLASS.':'.$this->id])
                    : null),
        };

        if ($refusal !== null) {
            throw $refusal;
        }

        DB::transaction(function () use ($trainer, $startsAt, $minutes, $capacity, $room): void {
            // Moved by the gym, it costs nobody who had a place anything to miss.
            if (! $this->starts_at->equalTo($startsAt)) {
                $this->bookings()->where('status', ClassBookingStatus::Booked)->update(['late_cancel_fee_minor' => null, 'no_show_fee_minor' => null]);
            }

            $moved = ! $this->starts_at->equalTo($startsAt) || $this->trainer_staff_id !== $trainer?->id;

            $this->forceFill([
                'trainer_staff_id' => $trainer?->id,
                'starts_at' => $startsAt->utc(),
                'minutes' => $minutes,
                'capacity' => $capacity,
                'room' => self::tidy($room),
            ])->save();

            if ($moved) {
                GroupClassChanged::dispatch($this);
            }

            $this->fillPlaces();
        });
    }

    /**
     * Cancel the class, with the reason why; its members are told.
     *
     * @throws ClassRefused
     */
    public function cancel(?Staff $by, string $reason, CarbonImmutable $now): void
    {
        if ($this->cancelled_at !== null) {
            throw ClassRefused::alreadyCancelled();
        }

        if ($this->starts_at->lessThanOrEqualTo($now)) {
            throw ClassRefused::alreadyStarted();
        }

        DB::transaction(function () use ($by, $reason, $now): void {
            $this->forceFill([
                'cancelled_at' => $now->utc(),
                'cancelled_by_staff_id' => $by?->id,
                'cancel_reason' => $reason,
            ])->save();

            GroupClassCancelled::dispatch($this);
        });
    }

    /**
     * Book the member a place: by staff, or by the member in the app (nobody).
     * When the class is full, they join the waiting list. See refusalToBook().
     *
     * @throws ClassRefused
     */
    public function book(Member $member, ?Staff $bookedBy, CarbonImmutable $now): ClassBooking
    {
        return DB::transaction(function () use ($member, $bookedBy, $now): ClassBooking {
            $groupClass = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $refusal = $groupClass->refusalToBook($member, $now);

            if ($refusal !== null) {
                throw $refusal;
            }

            $status = $groupClass->bookedCount() < $groupClass->capacity ? ClassBookingStatus::Booked : ClassBookingStatus::Waiting;
            $pass = $status === ClassBookingStatus::Booked && ! $groupClass->canBeTakenBy($member) ? $groupClass->passFor($member, lock: true) : null;

            $booking = new ClassBooking;
            $booking->forceFill([
                'organization_id' => $this->organization_id,
                'group_class_id' => $this->id,
                'member_id' => $member->id,
                'class_pass_id' => $pass?->id,
                'status' => $status,
                'booked_by_staff_id' => $bookedBy?->id,
            ]);

            // Someone waiting has no place yet, and gets its fees with it.
            if ($status === ClassBookingStatus::Booked) {
                $booking->keepFeesInForce();
            }

            $booking->save();

            return $booking;
        });
    }

    /**
     * Until when a member may give up a booked place in the app (GymRules).
     */
    public function cancelUntil(): CarbonImmutable
    {
        return $this->starts_at->subHours(GymRules::at($this->branch_id, $this->organization_id)->class_cancel_hours);
    }

    /**
     * Why the member can't book a place, or null when they can: the class
     * still to come and not cancelled, the member not archived and not
     * already in it, a membership that day that lets them take it here, and
     * no other class of theirs at the same time.
     */
    public function refusalToBook(Member $member, CarbonImmutable $now): ?ClassRefused
    {
        return match (true) {
            $this->cancelled_at !== null => ClassRefused::alreadyCancelled(),
            $this->starts_at->lessThanOrEqualTo($now) => ClassRefused::alreadyStarted(),
            $member->trashed() => ClassRefused::memberArchived(),
            $this->bookings()->where('member_id', $member->id)->where('status', '<>', ClassBookingStatus::Cancelled)->exists() => ClassRefused::alreadyBooked(),
            ! $this->canBeTakenBy($member) && $this->passFor($member) === null => match (true) {
                $this->membershipIncludingItFor($member) !== null => ClassRefused::noVisitsLeft(),
                $this->passesCovering($member)->isEmpty() => ClassRefused::notInPlan(),
                default => ClassRefused::noClassesLeftOnPass(),
            },
            ClassBooking::query()->where('member_id', $member->id)->whereIn('status', [ClassBookingStatus::Booked->value, ClassBookingStatus::Waiting->value])
                ->whereHas('groupClass', fn (Builder $classes) => $classes->whereNull('cancelled_at')->whereKeyNot($this->id)
                    ->where('starts_at', '<', $this->endsAt())
                    ->whereRaw('starts_at + make_interval(mins => minutes) > ?', [$this->starts_at->utc()]))
                ->exists() => ClassRefused::anotherClassThen(),
            default => null,
        };
    }

    /**
     * Whether the member's membership on the class's day lets them take it: a
     * membership active that day (not frozen), valid at the class's branch,
     * of a plan the class is in, and on a visit pack a visit for the day
     * (ADR 0063).
     */
    public function canBeTakenBy(Member $member): bool
    {
        $membership = $this->membershipIncludingItFor($member);

        return $membership !== null && $this->hasAVisitOn($membership);
    }

    /**
     * The member's membership on the class's day that includes it at its
     * branch, its visits aside.
     */
    public function membershipIncludingItFor(Member $member): ?Membership
    {
        $day = $this->day();
        $classType = $this->classType()->firstOrFail();

        return Membership::query()->where('member_id', $member->id)->notCancelled()
            ->where('starts_on', '<=', $day->toDateString())->where('ends_on', '>=', $day->toDateString())
            ->with('branches')
            ->get()
            ->first(fn (Membership $membership): bool => $membership->statusOn($day) === MembershipStatus::Active
                && ($membership->valid_at_all_branches || $membership->branches->contains('id', $this->branch_id))
                && $classType->isInPlan($membership->plan_id));
    }

    /**
     * Whether the membership has a visit for the class's day (ADR 0063): any
     * membership without a visit limit; on a visit pack, a day already used
     * or held (by another class that day), or else a visit free.
     */
    private function hasAVisitOn(Membership $membership): bool
    {
        if ($membership->visit_limit === null) {
            return true;
        }

        $timezone = $this->gymTimezone();
        $visits = app(Visits::class);

        return $visits->usedOnDay($membership, $this->day(), $timezone)
            || $visits->heldForDay($membership, $this->day(), $timezone)
            || ($visits->freeOn($timezone, $membership)[$membership->id] ?? 0) > 0;
    }

    /**
     * The class's day where the gym is.
     */
    private function day(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->starts_at->setTimezone($this->gymTimezone())->toDateString());
    }

    private function gymTimezone(): string
    {
        return Organization::query()->findOrFail($this->organization_id)->timezone;
    }

    /**
     * Mark everyone still only booked a no-show, once the class has started.
     * Returns how many.
     *
     * @throws ClassRefused
     */
    public function markTheRestNoShow(Staff $by, CarbonImmutable $now): int
    {
        if ($this->cancelled_at !== null) {
            throw ClassRefused::alreadyCancelled();
        }

        if ($this->starts_at->greaterThan($now)) {
            throw ClassRefused::notStartedYet();
        }

        return $this->bookings()->where('status', ClassBookingStatus::Booked)
            ->update(['status' => ClassBookingStatus::NoShow->value, 'marked_at' => $now->utc(), 'marked_by_staff_id' => $by->id]);
    }

    /**
     * Give free places to the members waiting, first come first, each told.
     */
    public function fillPlaces(): void
    {
        $free = $this->capacity - $this->bookedCount();

        foreach ($this->bookings()->where('status', ClassBookingStatus::Waiting)->with('member')->orderBy('id')->get() as $booking) {
            if ($free <= 0) {
                return;
            }

            $member = $booking->member;
            $pass = null;

            if ($member === null || $member->trashed()) {
                continue;
            }

            if (! $this->canBeTakenBy($member)) {
                $pass = $this->passFor($member, lock: true);

                if ($pass === null) {
                    continue;
                }
            }

            $booking->forceFill(['status' => ClassBookingStatus::Booked, 'class_pass_id' => $pass?->id]);

            // A place that comes too late to give up free costs nothing to miss.
            if (CarbonImmutable::now()->lessThanOrEqualTo($this->cancelUntil())) {
                $booking->keepFeesInForce();
            }

            $booking->save();
            $free--;
            ClassPlaceGiven::dispatch($booking);
        }
    }

    /**
     * The class pass a place in the class would be booked with (ADR 0057),
     * or null when none can: of the member's passes covering the class (see
     * passesCovering()), the one ending soonest with a class left to book.
     * Locked when asked, so two bookings can't take its last class.
     */
    public function passFor(Member $member, bool $lock = false): ?ClassPass
    {
        foreach ($this->passesCovering($member) as $pass) {
            $pass = $lock ? ClassPass::query()->whereKey($pass->id)->lockForUpdate()->firstOrFail() : $pass;

            if ($pass->classesLeftToBook() > 0) {
                return $pass;
            }
        }

        return null;
    }

    /**
     * The member's class passes that can be used for the class, ending
     * soonest first: not cancelled, running on the class's day (the gym's),
     * of a type covering its class type and used at its branch.
     *
     * @return Collection<int, ClassPass>
     */
    public function passesCovering(Member $member): Collection
    {
        $day = CarbonImmutable::parse($this->starts_at->setTimezone(Organization::query()->findOrFail($this->organization_id)->timezone)->toDateString())->toDateString();

        return ClassPass::query()
            ->where('member_id', $member->id)
            ->notCancelled()
            ->where('starts_on', '<=', $day)
            ->where('ends_on', '>=', $day)
            ->whereHas('passType', fn (Builder $types) => $types
                ->where(fn (Builder $types) => $types->where('covers_every_class', true)->orWhereHas('classTypes', fn (Builder $classTypes) => $classTypes->whereKey($this->class_type_id)))
                ->where(fn (Builder $types) => $types->where('available_at_all_branches', true)->orWhereHas('branches', fn (Builder $branches) => $branches->whereKey($this->branch_id))))
            ->orderBy('ends_on')
            ->orderBy('id')
            ->get();
    }

    /**
     * How many places are taken: booked, attended or no-show.
     */
    public function bookedCount(): int
    {
        return $this->booked_count ?? $this->bookings()->whereIn('status', ClassBookingStatus::takingAPlace())->count();
    }

    /**
     * How many members are waiting for a place.
     */
    public function waitingCount(): int
    {
        return $this->waiting_count ?? $this->bookings()->where('status', ClassBookingStatus::Waiting)->count();
    }

    /**
     * With the places taken and the members waiting counted, for lists.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withPlaceCounts(Builder $query): void
    {
        $query->withCount([
            'bookings as booked_count' => fn (Builder $bookings) => $bookings->whereIn('status', ClassBookingStatus::takingAPlace()),
            'bookings as waiting_count' => fn (Builder $bookings) => $bookings->where('status', ClassBookingStatus::Waiting),
        ]);
    }

    /** @return HasMany<ClassBooking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(ClassBooking::class);
    }

    /**
     * When the class ends.
     */
    public function endsAt(): CarbonImmutable
    {
        return $this->starts_at->addMinutes($this->minutes);
    }

    /**
     * Classes not cancelled.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notCancelled(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    /**
     * Classes starting within the moments, from the first up to the second.
     * Moments are compared in UTC, as they are stored.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function startingBetween(Builder $query, CarbonImmutable $from, CarbonImmutable $until): void
    {
        $query->where('starts_at', '>=', $from->utc())->where('starts_at', '<', $until->utc());
    }

    /**
     * The classes the staff member may see: at their branches, and only those
     * they teach for a trainer.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $branchIds = $staff->limitedToBranchIds();

        $query->when($branchIds !== null, fn (Builder $query) => $query->whereIn('branch_id', $branchIds))
            ->when($staff->role === StaffRole::Trainer, fn (Builder $query) => $query->where('trainer_staff_id', $staff->id));
    }

    private static function tidy(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : trim($text);
    }

    /** @return BelongsTo<ClassType, $this> */
    public function classType(): BelongsTo
    {
        return $this->belongsTo(ClassType::class)->withTrashed();
    }

    /** @return BelongsTo<ClassSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ClassSchedule::class, 'class_schedule_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'trainer_staff_id')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'minutes' => 'integer',
            'capacity' => 'integer',
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}
