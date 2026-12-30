<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchRules;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Filament\Staff\Pages\GymSettings;
use App\Filament\Staff\Resources\Branches\Pages\EditBranch;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * The fees for cancelling late and not coming (ADR 0087): what owners set,
 * and what each place and session keeps from when it was booked.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->branch = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $passType = ClassPassType::factory()->for($this->gym)->create(['classes_count' => 5]);
    $this->member = function () use ($passType): Member {
        $member = Member::factory()->for($this->branch, 'homeBranch')->create();
        ClassPass::factory()->for($member)->ofType($passType)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-30']);

        return $member;
    };
    $this->class = fn (int $hours, int $places = 10): GroupClass => GroupClass::factory()->for($this->branch)
        ->for(ClassType::factory()->for($this->gym), 'classType')->create(['starts_at' => CarbonImmutable::now()->addHours($hours)->utc(), 'capacity' => $places]);
    $this->book = fn (GroupClass $class, ?Member $member = null): ClassBooking => $class->book($member ?? ($this->member)(), null, CarbonImmutable::now());
    $this->setFees = fn (int $late, int $noShow) => GymRules::of($this->gym)->set(['class_late_cancel_fee' => $late, 'class_no_show_fee' => $noShow], $this->owner);
    $this->feesOf = fn (ClassBooking $booking): array => [$booking->refresh()->lateCancelFee()?->toDecimal(), $booking->noShowFee()?->toDecimal()];
});

it('keeps the fees a place was booked with, and the lower one when they come down', function () {
    $before = ($this->book)(($this->class)(24));
    ($this->setFees)(10000, 20000);
    $booking = ($this->book)(($this->class)(24));

    expect(($this->feesOf)($before))->toBe([null, null])
        ->and(($this->feesOf)($booking))->toBe(['100.00', '200.00']);

    ($this->setFees)(15000, 5000);
    expect(($this->feesOf)($booking))->toBe(['100.00', '50.00']);
    ($this->setFees)(0, 5000);
    expect(($this->feesOf)($booking))->toBe([null, '50.00']);
});

it('uses the fees of the class\'s branch', function () {
    ($this->setFees)(10000, 20000);
    BranchRules::of($this->branch)->set(['class_late_cancel_fee' => 0, 'class_no_show_fee' => 30000], $this->owner);

    expect(($this->feesOf)(($this->book)(($this->class)(24))))->toBe([null, '300.00']);
});

it('gives someone waiting the fees with their place, and none when it comes too late', function (int $hoursLeft, array $fees) {
    ($this->setFees)(10000, 20000);
    $class = ($this->class)(24, places: 1);
    $first = ($this->book)($class);
    $waiting = ($this->book)($class);
    expect(($this->feesOf)($waiting))->toBe([null, null]);

    $this->travelTo($class->starts_at->subHours($hoursLeft));
    $first->cancel($this->owner, CarbonImmutable::now());
    expect($waiting->refresh()->status->value)->toBe('booked')
        ->and(($this->feesOf)($waiting))->toBe($fees);
})->with(['in time' => [3, ['100.00', '200.00']], 'too late to cancel free' => [1, [null, null]]]);

it('takes the fees off places in a class the gym moves, not one it only changes', function () {
    ($this->setFees)(10000, 20000);
    $class = ($this->class)(24);
    $booking = ($this->book)($class);

    $class->change(null, $class->starts_at, 45, 12, 'Room 2', CarbonImmutable::now());
    expect(($this->feesOf)($booking))->toBe(['100.00', '200.00']);
    $class->change(null, $class->starts_at->addHour(), 45, 12, 'Room 2', CarbonImmutable::now());
    expect(($this->feesOf)($booking))->toBe([null, null]);
});

it('keeps them on training sessions too', function () {
    GymRules::of($this->gym)->set(['session_late_cancel_fee' => 15000, 'session_no_show_fee' => 25000, 'class_no_show_fee' => 100], $this->owner);
    $pack = TrainingPack::factory()->for(($this->member)())->for($this->branch)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-30']);
    $session = $pack->book(CarbonImmutable::now()->addDay(), 60, $this->owner, CarbonImmutable::now());

    expect($session->refresh()->lateCancelFee()?->toDecimal())->toBe('150.00')
        ->and($session->noShowFee()?->toDecimal())->toBe('250.00');
});

it('charges nothing at a gym that doesn\'t use invoices, and doesn\'t offer the fees', function () {
    ($this->setFees)(10000, 20000);
    $booking = ($this->book)(($this->class)(24));
    HiddenFeature::setTo($this->gym, [Feature::Invoices], $this->owner);

    expect(($this->feesOf)($booking))->toBe([null, null])
        ->and(($this->feesOf)(($this->book)(($this->class)(30))))->toBe([null, null]);

    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Livewire::test(GymSettings::class)->assertDontSee('Fee for not coming to a class')->assertSee('Members cancel a class in the app until');
});

it('lets owners set them as amounts, for the gym and for a branch', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $change = TestAction::make('change')->schemaComponent('fees');

    Livewire::test(GymSettings::class)
        ->assertSee(['Fee for not coming to a class', 'No fee'])
        ->callAction($change, ['class_no_show_fee' => '10,001'])
        ->assertHasActionErrors(['class_no_show_fee'])
        ->unmountAction()
        ->callAction($change, ['class_no_show_fee' => '1,250.50'])
        ->assertHasNoActionErrors();
    expect(GymRules::of($this->gym)->fee(GymRule::ClassNoShowFee))->toEqual(Money::of('1250.50'))
        ->and(MoneyLogText::of(ActivityRecord::query()->where('action', ActivityAction::GymRulesSet)->sole()))->toBe('Fee for not coming to a class: 1,250.50 ETB (was No fee)');

    Livewire::test(EditBranch::class, ['record' => $this->branch->id])
        ->assertSee('Same as the gym: 1,250.50 ETB')
        ->callAction(TestAction::make('changeBranchRules')->schemaComponent('rules'), ['class_no_show_fee' => '0'])
        ->assertHasNoActionErrors();
    expect(BranchRules::of($this->branch)->class_no_show_fee)->toBe(0)
        ->and(BranchRules::of($this->branch)->class_late_cancel_fee)->toBeNull();
});
