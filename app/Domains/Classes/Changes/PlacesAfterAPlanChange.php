<?php

declare(strict_types=1);

namespace App\Domains\Classes\Changes;

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Visits\Visits;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What becomes of the classes a member booked with their plan when it is
 * changed to another (ADR 0078), worked out before the change so the desk
 * sees it first. A place the new plan includes is kept. One it doesn't is
 * kept with a class pass that covers it and has a class left, and otherwise
 * lost, for the waiting list.
 */
final readonly class PlacesAfterAPlanChange
{
    /**
     * @param  list<ClassBooking>  $lost
     * @param  list<array{booking: ClassBooking, pass: ClassPass}>  $keptWithAPass
     */
    private function __construct(
        public array $lost,
        public array $keptWithAPass,
    ) {}

    public static function of(Membership $membership, Plan $plan, CarbonImmutable $today, CarbonImmutable $now): self
    {
        $member = $membership->member()->firstOrFail();
        $timezone = Organization::query()->findOrFail($membership->organization_id)->timezone;
        $startsOn = $membership->changesOn($today);
        $endsOn = $plan->endsOnFor($startsOn);
        $daysLater = (int) $membership->ends_on->diffInDays($endsOn);
        $queued = Membership::query()->where('member_id', $member->id)->notCancelled()->where('starts_on', '>', $membership->ends_on->toDateString())->with('branches')->get();

        // The days the new plan's visits go on, when it has a limit: today's counts on it too.
        $visitDays = app(Visits::class)->usedOnDay($membership, $startsOn, $timezone) ? [$startsOn->toDateString() => true] : [];
        $takenOnPasses = [];
        $lost = [];
        $keptWithAPass = [];

        foreach (self::placesOf($member, $startsOn, $timezone, $now) as $booking) {
            $groupClass = $booking->groupClass()->with('classType')->firstOrFail();
            $day = CarbonImmutable::parse($groupClass->starts_at->setTimezone($timezone)->toDateString());

            if ($day->isAfter($endsOn)) {
                $covered = $queued->contains(fn (Membership $next): bool => ! $day->isBefore($next->starts_on->addDays($daysLater))
                    && ! $day->isAfter($next->ends_on->addDays($daysLater))
                    && ($next->valid_at_all_branches || $next->branches->contains('id', $groupClass->branch_id))
                    && self::typeOf($groupClass)->isInPlan($next->plan_id));
            } else {
                $covered = ($plan->available_at_all_branches || $plan->branches->contains('id', $groupClass->branch_id))
                    && self::typeOf($groupClass)->isInPlan($plan->id)
                    && ($plan->visit_limit === null || isset($visitDays[$day->toDateString()]) || count($visitDays) < $plan->visit_limit);

                if ($covered) {
                    $visitDays[$day->toDateString()] = true;
                }
            }

            if ($covered) {
                continue;
            }

            $pass = $groupClass->passesCovering($member)->first(fn (ClassPass $pass): bool => $pass->classesLeftToBook() > ($takenOnPasses[$pass->id] ?? 0));

            if ($pass === null) {
                $lost[] = $booking;
            } else {
                $takenOnPasses[$pass->id] = ($takenOnPasses[$pass->id] ?? 0) + 1;
                $keptWithAPass[] = ['booking' => $booking, 'pass' => $pass];
            }
        }

        return new self($lost, $keptWithAPass);
    }

    /**
     * Give up the places lost, and hold the others with their passes. Called
     * by the change of plan, in its transaction.
     */
    public function settle(Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($by, $now): void {
            foreach ($this->keptWithAPass as ['booking' => $booking, 'pass' => $pass]) {
                $booking->forceFill(['class_pass_id' => $pass->id])->save();
            }

            foreach ($this->lost as $booking) {
                $booking->cancel($by, $now);
            }
        });
    }

    /**
     * The places the member booked with their plan in classes still to come,
     * from the day the new plan starts, the soonest first.
     *
     * @return iterable<ClassBooking>
     */
    private static function placesOf(Member $member, CarbonImmutable $startsOn, string $timezone, CarbonImmutable $now): iterable
    {
        $from = CarbonImmutable::parse($startsOn->toDateString(), $timezone)->max($now)->utc();

        return ClassBooking::query()
            ->where('member_id', $member->id)
            ->where('status', ClassBookingStatus::Booked)
            ->whereNull('class_pass_id')
            ->whereHas('groupClass', fn (Builder $classes) => $classes->whereNull('cancelled_at')->where('starts_at', '>', $from))
            ->orderBy(GroupClass::query()->select('starts_at')->whereColumn('group_classes.id', 'class_bookings.group_class_id'))
            ->get();
    }

    private static function typeOf(GroupClass $groupClass): ClassType
    {
        return $groupClass->classType()->firstOrFail();
    }
}
