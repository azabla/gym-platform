<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\Models\PlatformActivity;
use App\Domains\Organizations\Models\Organization;
use App\Domains\PlatformBilling\Models\GymInvoice;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformDetails;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Filament\Admin\Pages\PlatformDetailsPage;
use App\Reports\PlatformLogText;
use Livewire\Livewire;

beforeEach(function () {
    config(['platform.name' => 'Gym Platform', 'platform.tin' => null, 'platform.address' => 'Addis Ababa', 'platform.phone' => null, 'platform.pay_to' => ['CBE: 1000']]);
    $this->admin = actingAsPlatformAdminInPanel();
});

it('uses the server\'s settings until an admin saves them', function () {
    expect(PlatformDetails::current()->isSaved())->toBeFalse()
        ->and(PlatformDetails::current()->pay_to)->toBe(['CBE: 1000']);
    $this->get(PlatformDetailsPage::getUrl())->assertOk()->assertSee(['From the server', 'CBE: 1000']);

    Livewire::test(PlatformDetailsPage::class)
        ->mountAction('change')
        ->assertActionDataSet(['name' => 'Gym Platform', 'address' => 'Addis Ababa'])
        ->setActionData(['name' => 'Gym Platform PLC', 'tin' => '0099887766', 'pay_to' => [['account' => 'CBE: 1000123456789'], ['account' => ' Telebirr: 0911000000 ']]])
        ->callMountedAction()
        ->assertHasNoActionErrors();
    config(['platform.name' => 'Something Else']);

    expect(PlatformDetails::current()->name)->toBe('Gym Platform PLC')
        ->and(PlatformDetails::current()->pay_to)->toBe(['CBE: 1000123456789', 'Telebirr: 0911000000'])
        ->and(PlatformDetails::query()->count())->toBe(1);

    $line = PlatformActivity::query()->sole();
    expect($line->action)->toBe(PlatformAction::PlatformDetailsChanged)
        ->and(PlatformLogText::of($line))->toBe('name: Gym Platform PLC (was Gym Platform) · TIN: 0099887766 (was none) · accounts to pay into: CBE: 1000123456789, Telebirr: 0911000000 (was CBE: 1000)');
});

it('refuses a TIN that isn\'t 10 digits and an empty name', function () {
    Livewire::test(PlatformDetailsPage::class)
        ->callAction('change', ['name' => '', 'tin' => '123'])
        ->assertHasActionErrors(['name' => 'required', 'tin' => 'regex']);

    expect(PlatformDetails::current()->isSaved())->toBeFalse();
});

it('keeps on each invoice who issued it, and shows today\'s accounts on all of them', function () {
    $gym = Organization::factory()->create();
    GymSubscription::start($gym, new SubscriptionTerms(PlatformPlan::factory()->create()));
    $old = GymInvoice::issueNext($gym);
    PlatformDetails::set('Gym Platform PLC', '0099887766', 'Bole', '0911 00 00 00', ['Telebirr: 0911000000'], $this->admin);
    $this->travel(1)->months();
    $new = GymInvoice::issueNext($gym);

    $this->get(route('platform-bill.invoice', $old->getKey()))
        ->assertSee(['Gym Platform', 'Addis Ababa', 'Telebirr: 0911000000'])
        ->assertDontSee(['Gym Platform PLC', '0099887766', 'CBE: 1000']);
    $this->get(route('platform-bill.invoice', $new->getKey()))
        ->assertSee(['Gym Platform PLC', '0099887766', 'Bole', '0911 00 00 00', 'Telebirr: 0911000000']);
});
