<?php

declare(strict_types=1);

use App\Domains\Members\Models\Audience;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\SaveAudienceAction;
use App\Filament\Staff\Resources\Audiences\Pages\EditAudience;
use App\Filament\Staff\Resources\Audiences\Pages\ListAudiences;
use App\Filament\Staff\Resources\Members\Pages\ListMembers;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('1,500')]);
    $this->lapsed = Member::factory()->for($this->main, 'homeBranch')->count(2)->create();
    $this->lapsed->each(fn (Member $member) => Membership::factory()->for($member)->for($plan)->create(['starts_on' => '2026-10-01', 'ends_on' => '2026-10-31']));
    Member::factory()->for($this->main, 'homeBranch')->create();
});

it('saves the Members list\'s filters as an audience, saying first how many it holds', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListMembers::class)
        ->filterTable('lapsed', true)
        ->filterTable('home_branch_id', $this->main->id)
        ->mountAction(TestAction::make(SaveAudienceAction::class))
        ->assertMountedActionModalSee('It holds 2 members now. Home branch: Main, To win back.')
        ->fillForm(['name' => 'To win back at Main'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Audience To win back at Main saved.');

    $audience = Audience::query()->sole();
    expect($audience->audienceRules()->toArray())->toBe(['home_branch_id' => $this->main->id, 'to_win_back' => true])
        ->and($audience->created_by_staff_id)->toBe($owner->id);
});

it('refuses to save with no filter set', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListMembers::class)
        ->callAction(TestAction::make(SaveAudienceAction::class), ['name' => 'Everyone'])
        ->assertNotified('Set at least one filter first.');

    expect(Audience::query()->count())->toBe(0);
});

it('lists audiences with how many they hold now, and changes one', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $audience = Audience::factory()->for($this->gym)->create(['name' => 'Lapsed', 'rules' => ['to_win_back' => true]]);

    Livewire::test(ListAudiences::class)
        ->assertCanSeeTableRecords([$audience])
        ->assertTableColumnStateSet('members_now', '2', $audience);

    Livewire::test(EditAudience::class, ['record' => $audience->getRouteKey()])
        ->assertFormSet(['name' => 'Lapsed', 'to_win_back' => true])
        ->fillForm(['name' => 'Lapsed at Main', 'home_branch_id' => $this->main->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($audience->fresh()->audienceRules()->toArray())->toBe(['home_branch_id' => $this->main->id, 'to_win_back' => true]);

    Livewire::test(ListAudiences::class)->callTableAction('delete', $audience);
    expect($audience->fresh()->trashed())->toBeTrue();
});

it('lets a manager change only their own audiences, and keeps them from receptionists', function () {
    $owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $ownersAudience = Audience::factory()->for($this->gym)->create(['created_by_staff_id' => $owner->id]);
    $manager = actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    $managersAudience = Audience::factory()->for($this->gym)->create(['created_by_staff_id' => $manager->id]);

    Livewire::test(ListAudiences::class)
        ->assertCanSeeTableRecords([$ownersAudience, $managersAudience])
        ->assertTableActionHidden('edit', $ownersAudience)
        ->assertTableActionVisible('edit', $managersAudience);

    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    Livewire::test(ListAudiences::class)->assertForbidden();
    Livewire::test(ListMembers::class)->assertActionHidden(TestAction::make(SaveAudienceAction::class));
});
