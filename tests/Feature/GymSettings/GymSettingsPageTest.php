<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Invoice;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\GymSettings;
use App\Filament\Staff\Pages\PlatformPlanPage;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->in = fn (string $section, string $action = 'change'): TestAction => TestAction::make($action)->schemaComponent($section);
});

it('shows the gym\'s numbers in words, and lets an owner change them', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(GymSettings::class)
        ->assertSee(['Bookings', '12 hours before', '5 days before, 3 days before, 1 day before', '09:00', '90 minutes'])
        ->callAction(($this->in)('bookings'), ['class_cancel_hours' => '4', 'session_reminder_hours' => ''])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved.')
        ->assertRedirect(GymSettings::getUrl());

    expect(GymRules::of($this->gym)->class_cancel_hours)->toBe(4)
        ->and(GymRules::of($this->gym)->session_reminder_hours)->toBeNull();

    Livewire::test(GymSettings::class)->assertSee('4 hours before');
});

it('changes the reminder days with the one that goes by SMS, and turns them off', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(GymSettings::class)
        ->callAction(($this->in)('reminders'), ['membership_reminder_days' => ['7', '1'], 'membership_sms_day' => '3'])
        ->assertHasActionErrors(['membership_sms_day'])
        ->unmountAction()
        ->callAction(($this->in)('reminders'), ['membership_reminder_days' => ['1', '7'], 'membership_sms_day' => '7', 'pack_reminder_days' => [], 'reminders_from_hour' => '18'])
        ->assertHasNoActionErrors();

    $rules = GymRules::of($this->gym);
    expect($rules->membership_reminder_days)->toBe([7, 1])
        ->and($rules->membership_sms_day)->toBe(7)
        ->and($rules->pack_reminder_days)->toBe([])
        ->and($rules->due_reminder_days)->toBe([3, 0, -3])
        ->and($rules->reminders_from_hour)->toBe(18);
});

it('refuses a number out of range', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(GymSettings::class)
        ->callAction(($this->in)('door'), ['check_in_again_minutes' => 241, 'inside_minutes' => 10])
        ->assertHasActionErrors(['check_in_again_minutes', 'inside_minutes']);
});

it('shows everyone else the numbers without a way to change them', function (StaffRole $role) {
    actingAsStaffInPanel($this->gym, $role);

    Livewire::test(GymSettings::class)
        ->assertSee('12 hours before')
        ->assertActionDoesNotExist(($this->in)('bookings'))
        ->assertActionDoesNotExist(($this->in)('reminders'))
        ->assertActionDoesNotExist(($this->in)('codes'))
        ->assertActionDoesNotExist(($this->in)('door'))
        ->assertActionDoesNotExist(($this->in)('features', 'chooseFeatures'));
})->with([[StaffRole::Manager], [StaffRole::Receptionist]]);

it('says what is still open before switching a feature off, and shows it afterwards', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $branch = Branch::factory()->for($this->gym)->create();
    Invoice::raise($owner, Member::factory()->for($branch, 'homeBranch')->create(), $branch, [['description' => 'Locker', 'quantity' => 1, 'unit_price' => Money::of('300')]]);
    $kept = array_values(array_diff(array_column(Feature::cases(), 'value'), ['shop', 'invoices']));

    Livewire::test(GymSettings::class)
        ->mountAction(($this->in)('features', 'chooseFeatures'))
        ->assertMountedActionModalDontSee('Still to finish')
        ->setActionData(['features' => $kept])
        ->assertMountedActionModalSee(['Still to finish in what you switch off', 'Member invoices: 1 invoice to be paid'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertRedirect(GymSettings::getUrl());

    expect(HiddenFeature::query()->pluck('feature')->all())->toEqualCanonicalizing([Feature::Shop, Feature::Invoices]);

    Livewire::test(GymSettings::class)->assertSee(['Off, once this is finished', '1 invoice to be paid']);
    Livewire::test(PlatformPlanPage::class)->assertSee('Included, switched off by you');
});

it('leaves out numbers and features the plan lacks, and keeps one off that the plan lost', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    HiddenFeature::setTo($this->gym, [Feature::Shop], actingAsStaffInPanel($this->gym, StaffRole::Owner));
    GymSubscription::start($this->gym, new SubscriptionTerms(PlatformPlan::factory()->including([Feature::Leads])->create()));

    Livewire::test(GymSettings::class)
        ->assertDontSee(['Bookings', 'How long codes last', 'Desk shop'])
        ->assertSee('Leads and trials')
        ->callAction(($this->in)('features', 'chooseFeatures'), ['features' => []])
        ->assertHasNoActionErrors();

    expect(HiddenFeature::query()->pluck('feature')->all())->toEqualCanonicalizing([Feature::Shop, Feature::Leads])
        ->and(app(Packages::class)->isHidden(Feature::Shop))->toBeFalse();
});
