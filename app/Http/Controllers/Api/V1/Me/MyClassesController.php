<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domains\Billing\Fees\MissedFees;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\CurrentMember;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Me\CancelForAFeeRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

/**
 * Group classes in the members app (ADR 0055): the timetable with places
 * left and whether the member can book each, booking a place (or joining the
 * waiting list), giving one up, and the member's own bookings.
 */
class MyClassesController extends Controller
{
    /**
     * The classes from today for two weeks (or ?from= and ?to=, days where
     * the gym is, a fortnight at most), soonest first, not cancelled ones.
     * Each says whether and why not the member can book it.
     */
    public function index(Request $request, CurrentMember $currentMember, CurrentOrganization $currentOrganization): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $gym = $currentOrganization->get();
        $from = $request->filled('from') ? CarbonImmutable::parse($request->string('from')->toString()) : $gym->today();
        $to = $request->filled('to') ? CarbonImmutable::parse($request->string('to')->toString()) : $from->addDays(ClassSchedule::DAYS_AHEAD - 1);
        $to = $to->greaterThan($from->addDays(ClassSchedule::DAYS_AHEAD - 1)) ? $from->addDays(ClassSchedule::DAYS_AHEAD - 1) : $to;
        $member = $currentMember->get();

        $classes = GroupClass::query()
            ->notCancelled()
            ->withPlaceCounts()
            ->startingBetween(CarbonImmutable::parse($from->toDateString(), $gym->timezone), CarbonImmutable::parse($to->addDay()->toDateString(), $gym->timezone))
            ->when($request->filled('branch_id'), fn ($query) => $query->where('branch_id', $request->integer('branch_id')))
            ->with(['classType', 'branch', 'trainer.user'])
            ->orderBy('starts_at')
            ->get();

        $mine = ClassBooking::query()->where('member_id', $member->id)->where('status', '<>', ClassBookingStatus::Cancelled)
            ->whereIn('group_class_id', $classes->modelKeys())->get()->keyBy('group_class_id');

        return response()->json(['data' => $classes->map(fn (GroupClass $groupClass): array => self::describe($groupClass, $member, $mine))->values()->all()]);
    }

    /**
     * Book a place in the class: `201` with the booking, `status` `booked`,
     * or `waiting` when it is full. What the rules refuse is a 422.
     */
    public function book(CurrentMember $currentMember, int $groupClass): JsonResponse
    {
        $booking = GroupClass::query()->notCancelled()->findOrFail($groupClass)->book($currentMember->get(), null, CarbonImmutable::now());

        return response()->json(['data' => self::booking($booking->load('groupClass.classType', 'groupClass.branch'))], Response::HTTP_CREATED);
    }

    /**
     * Give up a place, or leave the waiting list: a booked place until the
     * class's `cancel_until`, which each gym sets (ADR 0082). A freed place
     * goes to the first member waiting. Later it costs `cancel_fee_now` when
     * the gym has a fee: send that amount as `fee`, such as "100.00", once
     * the member agreed. It is a `422` on `fee` without it, or when the fee
     * changed since (ADR 0087).
     */
    public function cancel(CancelForAFeeRequest $request, CurrentMember $currentMember, int $classBooking): JsonResponse
    {
        $booking = ClassBooking::query()->where('member_id', $currentMember->get()->id)->findOrFail($classBooking);
        MissedFees::cancelAsTheMember($booking, $request->fee(), CarbonImmutable::now());

        return response()->json(['data' => self::booking($booking->refresh()->load('groupClass.classType', 'groupClass.branch'))]);
    }

    /**
     * The member's places in classes, newest first, 25 a page: booked,
     * waiting, attended, no-show or cancelled.
     */
    public function bookings(CurrentMember $currentMember): JsonResponse
    {
        $page = ClassBooking::query()->where('member_id', $currentMember->get()->id)
            ->with(['groupClass.classType', 'groupClass.branch'])
            ->orderByDesc('id')
            ->paginate(25);

        return response()->json([
            'data' => collect($page->items())->map(fn (ClassBooking $booking): array => self::booking($booking))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * @param  Collection<int, ClassBooking>  $mine
     * @return array<string, mixed>
     */
    private static function describe(GroupClass $groupClass, Member $member, Collection $mine): array
    {
        $booking = $mine->get($groupClass->id);
        $refusal = $booking === null ? $groupClass->refusalToBook($member, CarbonImmutable::now()) : null;

        return [
            ...self::classOf($groupClass),
            'places_left' => max(0, $groupClass->capacity - $groupClass->bookedCount()),
            'waiting' => $groupClass->waitingCount(),
            'my_booking' => $booking === null ? null : ['id' => $booking->id, 'status' => $booking->status, 'booked_with' => self::bookedWith($booking)],
            'late_cancel_fee' => self::inForce($groupClass, GymRule::ClassLateCancelFee),
            'no_show_fee' => self::inForce($groupClass, GymRule::ClassNoShowFee),
            'can_book' => $booking === null && $refusal === null,
            'why_not' => $refusal?->getMessage(),
            'books_with' => $booking === null && $refusal === null ? self::booksWith($groupClass, $member) : null,
        ];
    }

    /**
     * A fee a booking made now would keep (ADR 0087), or null for none.
     */
    private static function inForce(GroupClass $groupClass, GymRule $rule): ?Money
    {
        $fee = GymRules::at($groupClass->branch_id, $groupClass->organization_id)->fee($rule);

        return $fee->isPositive() ? $fee : null;
    }

    /**
     * What a booking now would use (ADR 0057): the member's plan, or the
     * class pass it would take a class off.
     *
     * @return array{kind: string, class_pass: array{id: int, name: string}|null}
     */
    private static function booksWith(GroupClass $groupClass, Member $member): array
    {
        $pass = $groupClass->canBeTakenBy($member) ? null : $groupClass->passFor($member);

        return ['kind' => $pass === null ? 'plan' : 'class_pass', 'class_pass' => $pass === null ? null : ['id' => $pass->id, 'name' => $pass->typeName()]];
    }

    /**
     * What a place was booked with: the plan, or a class pass (ADR 0057).
     *
     * @return array{kind: string, class_pass: array{id: int, name: string}|null}
     */
    private static function bookedWith(ClassBooking $booking): array
    {
        return $booking->class_pass_id === null
            ? ['kind' => 'plan', 'class_pass' => null]
            : ['kind' => 'class_pass', 'class_pass' => ['id' => $booking->class_pass_id, 'name' => (string) $booking->classPass?->typeName()]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function booking(ClassBooking $booking): array
    {
        $groupClass = $booking->groupClass;

        return [
            'id' => $booking->id,
            'status' => $booking->status,
            'booked_with' => self::bookedWith($booking),
            'late_cancel_fee' => $booking->lateCancelFee(),
            'no_show_fee' => $booking->noShowFee(),
            'cancel_fee_now' => $booking->feeToCancelAt(CarbonImmutable::now()),
            'can_cancel' => $groupClass !== null && $booking->refusalToCancel($groupClass, true, CarbonImmutable::now()) === null,
            'class' => $groupClass === null ? null : self::classOf($groupClass),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function classOf(GroupClass $groupClass): array
    {
        return [
            'id' => $groupClass->id,
            'class_type' => ['id' => $groupClass->class_type_id, 'name' => (string) $groupClass->classType?->name, 'description' => $groupClass->classType?->description],
            'branch' => ['id' => $groupClass->branch_id, 'name' => (string) $groupClass->branch?->name],
            'trainer' => $groupClass->trainer_staff_id === null ? null : (string) $groupClass->trainer?->user?->name,
            'starts_at' => $groupClass->starts_at->setTimezone(app(CurrentOrganization::class)->get()->timezone)->toIso8601String(),
            'cancel_until' => $groupClass->cancelUntil()->setTimezone(app(CurrentOrganization::class)->get()->timezone)->toIso8601String(),
            'minutes' => $groupClass->minutes,
            'room' => $groupClass->room,
            'capacity' => $groupClass->capacity,
            'cancelled' => $groupClass->cancelled_at !== null,
        ];
    }
}
