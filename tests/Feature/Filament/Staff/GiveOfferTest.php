<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Notifications\Models\PushToken;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Staff\Actions\GiveOfferAction;
use App\Filament\Staff\Resources\Members\Pages\ListMembers;
use App\Filament\Staff\Resources\PromoCodes\Pages\ListPromoCodes;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => '0922 34 56 78']);
    $this->abebe = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->sara = Member::factory()->for($this->bole, 'homeBranch')->create();

    $hanasPhone = User::factory()->withPhone('0922 34 56 78')->create()->createToken('Hana\'s phone');
    PushToken::register($hanasPhone->accessToken->tokenable_id, $hanasPhone->accessToken->id, 'hanas-fcm-token', null);
});

it('gives the chosen members one offer, each with their own code, saying first how many and how', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListMembers::class)
        ->selectTableRecords([$this->hana, $this->abebe])
        ->mountAction(TestAction::make(GiveOfferAction::class)->table()->bulk())
        ->assertMountedActionModalSee('2 members get their own code. 1 has no app and is told by SMS.')
        ->fillForm(['offer' => 'Win back December', 'discount' => '20%'])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(PromoCode::query()->where('offer', 'Win back December')->pluck('member_id')->sort()->values()->all())
        ->toBe(collect([$this->hana->id, $this->abebe->id])->sort()->values()->all());
});

it('needs the offer\'s name, and gives a manager only their branches\' members', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(ListMembers::class)
        ->selectTableRecords([$this->hana])
        ->callAction(TestAction::make(GiveOfferAction::class)->table()->bulk(), ['discount' => '20%'])
        ->assertHasFormErrors(['offer' => 'required']);

    Livewire::test(ListMembers::class)
        ->selectTableRecords([$this->hana, $this->sara])
        ->mountAction(TestAction::make(GiveOfferAction::class)->table()->bulk())
        ->assertMountedActionModalSee('1 member gets their own code.')
        ->fillForm(['offer' => 'Win back', 'discount' => '500'])
        ->callMountedAction();

    expect(PromoCode::query()->pluck('member_id')->all())->toBe([$this->hana->id]);
});

it('keeps the action from receptionists, and filters promo codes by offer', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    Livewire::test(ListMembers::class)->assertActionHidden(TestAction::make(GiveOfferAction::class)->table()->bulk());

    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    PromoCode::giveToEach([$this->hana, $this->abebe], 'Win back December', '20%', $owner, CarbonImmutable::parse('2026-12-01'));
    $newYear = PromoCode::factory()->for($this->gym)->create(['code' => 'NEWYEAR']);

    Livewire::test(ListPromoCodes::class)
        ->filterTable('offer', 'Win back December')
        ->assertCountTableRecords(2)
        ->assertCanNotSeeTableRecords([$newYear]);
});
