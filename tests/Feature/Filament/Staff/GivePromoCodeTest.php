<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Staff\Actions\GivePromoCodeAction;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use App\Filament\Staff\Resources\PromoCodes\Pages\EditPromoCode;
use App\Filament\Staff\Resources\PromoCodes\Pages\ListPromoCodes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
});

it('gives the member a code of their own from their page, ending in 30 days unless changed', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ViewMember::class, ['record' => $this->hana->getRouteKey()])
        ->mountAction(GivePromoCodeAction::class)
        ->assertSchemaStateSet(['ends_on' => '2026-12-31', 'covers_plans' => true, 'covers_training' => true, 'covers_class_passes' => true])
        ->fillForm(['discount' => '25%', 'covers_class_passes' => false, 'note' => 'Sorry about the broken shower'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $code = PromoCode::query()->sole();
    expect($code->member_id)->toBe($this->hana->id)
        ->and($code->discount)->toBe('25%')
        ->and($code->max_uses)->toBe(1)
        ->and($code->ends_on->toDateString())->toBe('2026-12-31')
        ->and($code->training_cover)->toBe(Coverage::All)
        ->and($code->class_passes_cover)->toBe(Coverage::None)
        ->and($code->note)->toBe('Sorry about the broken shower');
});

it('refuses a discount it can\'t read', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ViewMember::class, ['record' => $this->hana->getRouteKey()])
        ->callAction(GivePromoCodeAction::class, ['discount' => 'lots'])
        ->assertHasActionErrors(['discount']);

    expect(PromoCode::query()->count())->toBe(0);
});

it('lets owners and managers at the member\'s branch give codes, and nobody else', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    Livewire::test(ViewMember::class, ['record' => $this->hana->getRouteKey()])->assertActionHidden(GivePromoCodeAction::class);

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->bole);
    Livewire::test(ViewMember::class, ['record' => $this->hana->getRouteKey()])->assertActionHidden(GivePromoCodeAction::class);

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    Livewire::test(ViewMember::class, ['record' => $this->hana->getRouteKey()])->assertActionVisible(GivePromoCodeAction::class);
});

it('lists whose a code is, filters the codes for one member, and lets the member\'s branch manager edit it', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $forHana = PromoCode::giveTo($this->hana, '20%', $owner, CarbonImmutable::parse('2026-12-01'), note: 'Win back');
    $newYear = PromoCode::factory()->for($this->gym)->create(['code' => 'NEWYEAR']);

    Livewire::test(ListPromoCodes::class)
        ->assertSeeInOrder(['Hana Girma', 'Win back'])
        ->filterTable('for_one_member', true)
        ->assertCanSeeTableRecords([$forHana])
        ->assertCanNotSeeTableRecords([$newYear]);

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(EditPromoCode::class, ['record' => $forHana->getRouteKey()])
        ->assertOk()
        ->assertSee('Only for')
        ->assertSee('Hana Girma');
});
