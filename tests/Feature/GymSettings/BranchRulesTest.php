<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Attendance\Access\AccessEvaluator;
use App\Domains\Attendance\Enums\CheckInDenial;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchRules;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Resources\Branches\Pages\EditBranch;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

/*
 * Numbers a branch has of its own instead of the gym's (ADR 0087): how late
 * members may cancel, and what the door does.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    [$this->main, $this->bole] = [Branch::factory()->for($this->gym)->create(['name' => 'Main']), Branch::factory()->for($this->gym)->create(['name' => 'Bole'])];
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->in = fn (int $hours): CarbonImmutable => CarbonImmutable::now()->addHours($hours)->utc();
});

it('counts a branch\'s own number there, and the gym\'s everywhere else and for the rest', function () {
    BranchRules::of($this->bole)->set(['class_cancel_hours' => 6], $this->owner);
    GymRules::of($this->gym)->set(['class_cancel_hours' => 3, 'session_cancel_hours' => 24], $this->owner);

    expect(GymRules::at($this->bole->id, $this->gym)->only(['class_cancel_hours', 'session_cancel_hours']))->toBe(['class_cancel_hours' => 6, 'session_cancel_hours' => 24])
        ->and(GymRules::at($this->main->id, $this->gym)->class_cancel_hours)->toBe(3)
        ->and(GymRules::of($this->gym)->class_cancel_hours)->toBe(3)
        ->and(fn () => GymRules::at($this->bole->id, $this->gym)->set(['class_cancel_hours' => 1], $this->owner))->toThrow(LogicException::class);

    BranchRules::of($this->bole)->set(['class_cancel_hours' => null], $this->owner);
    expect(GymRules::at($this->bole->id, $this->gym)->class_cancel_hours)->toBe(3);
});

it('lets members cancel until the time of the class\'s branch, and of the training\'s', function () {
    BranchRules::of($this->bole)->set(['class_cancel_hours' => 6, 'session_cancel_hours' => 2], $this->owner);
    $refusalAt = function (Branch $branch): ?ClassRefused {
        $class = GroupClass::factory()->for($branch)->for(ClassType::factory()->for($this->gym), 'classType')->create(['starts_at' => ($this->in)(4)]);
        $booking = (new ClassBooking)->forceFill(['group_class_id' => $class->id, 'member_id' => $this->member->id, 'status' => 'booked']);
        $booking->save();

        return $booking->refusalToCancel($class, true, CarbonImmutable::now());
    };
    $session = fn (Branch $branch): ?TrainingRefused => TrainingSession::factory()
        ->for(TrainingPack::factory()->for($this->member)->for($branch), 'pack')->create(['starts_at' => ($this->in)(4)])
        ->refusalToCancel(true, CarbonImmutable::now());

    expect($refusalAt($this->main))->toBeNull()
        ->and($refusalAt($this->bole)?->getMessage())->toContain('6 hours')
        ->and($session($this->main)?->getMessage())->toContain('12 hours')
        ->and($session($this->bole))->toBeNull();
});

it('uses the minutes of the branch at the door, in its list and in who is inside', function () {
    Membership::factory()->for($this->member)->for(Plan::factory()->for($this->gym))->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-30', 'valid_at_all_branches' => true]);
    $other = Member::factory()->for($this->main, 'homeBranch')->create();

    foreach ([[$this->member, $this->bole], [$other, $this->main]] as [$member, $branch]) {
        CheckIn::factory()->for($member)->for($branch)->create(['checked_in_at' => CarbonImmutable::now()->subMinutes(30)]);
    }

    BranchRules::of($this->bole)->set(['check_in_again_minutes' => 60, 'inside_minutes' => 20], $this->owner);
    $denial = fn (Branch $branch): ?CheckInDenial => app(AccessEvaluator::class)->evaluate($this->member, $branch)->denial;

    expect($denial($this->bole))->toBe(CheckInDenial::AlreadyCheckedIn)
        ->and($denial($this->main))->toBeNull()
        ->and(CheckIn::insideNow(null))->toBe([$this->main->id => 1])
        ->and(CheckIn::insideNow([$this->bole->id]))->toBe([]);

    GymRules::of($this->gym)->set(['inside_minutes' => 20], $this->owner);
    BranchRules::of($this->bole)->set(['inside_minutes' => 45], $this->owner);
    expect(CheckIn::insideNow(null))->toBe([$this->bole->id => 1]);
});

it('refuses a number out of range, or one that is the whole gym\'s', function (string $rule, mixed $value) {
    expect(fn () => BranchRules::of($this->bole)->set([$rule => $value], $this->owner))->toThrow(InvalidArgumentException::class)
        ->and(BranchRules::query()->count())->toBe(0);
})->with([['class_cancel_hours', 73], ['inside_minutes', 14], ['promo_code_days', 30]]);

it('logs what changed at which branch, and what it was', function () {
    BranchRules::of($this->bole)->set(['class_cancel_hours' => 4, 'inside_minutes' => null], $this->owner);
    BranchRules::of($this->bole)->set(['class_cancel_hours' => 4], $this->owner);
    BranchRules::of($this->bole)->set(['class_cancel_hours' => null], $this->owner);

    $records = ActivityRecord::query()->where('action', ActivityAction::BranchRulesSet)->orderBy('id')->get();
    expect($records->map(MoneyLogText::of(...))->all())->toBe([
        'Bole: Members cancel a class in the app until: 4 hours before (was the gym\'s)',
        'Bole: Members cancel a class in the app until: the gym\'s (was 4 hours before)',
    ])->and($records->pluck('branch_id')->unique()->all())->toBe([$this->bole->id]);
});

it('asks for a branch\'s numbers wherever they may differ, never the gym\'s', function () {
    // Only what is said about the whole gym may read them with of().
    $found = [];

    foreach (glob(base_path('app/{Domains,Dashboards,Console,Http,Filament}/{,*/,*/*/,*/*/*/,*/*/*/*/}*.php'), GLOB_BRACE) as $file) {
        if (preg_match('/GymRules::of\([^;]*->(class_cancel_hours|session_cancel_hours|inside_minutes|check_in_again_minutes)/', (string) file_get_contents($file)) === 1) {
            $found[] = basename($file);
        }
    }

    // The gym's own is for phones that don't know of branches' yet.
    expect($found)->toBe(['DoorList.php']);
});

it('shows and changes them on the branch\'s page, for owners', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $change = TestAction::make('changeBranchRules')->schemaComponent('rules');

    $page = fn () => Livewire::test(EditBranch::class, ['record' => $this->bole->id]);
    $page()->assertSee('Same as the gym: 2 hours before')
        ->callAction($change, ['class_cancel_hours' => '99'])
        ->assertHasActionErrors(['class_cancel_hours'])
        ->unmountAction()
        ->callAction($change, ['class_cancel_hours' => '5'])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved.')
        ->assertSee('5 hours before');
    $page()->callAction($change, ['class_cancel_hours' => ''])->assertSee('Same as the gym: 2 hours before');

    actingAsStaffInPanel($this->gym, StaffRole::Manager);
    $page()->assertSee('Same as the gym: 2 hours before')->assertActionDoesNotExist($change);
});

it('leaves out numbers about what the gym doesn\'t use', function () {
    HiddenFeature::setTo($this->gym, [Feature::Training], $this->owner);
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(EditBranch::class, ['record' => $this->bole->id])->assertDontSee('Members cancel a training session in the app until');
});
