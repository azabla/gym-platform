<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Staff\Resources\RepeatingExpenses\Pages\ListRepeatingExpenses;
use App\Filament\Staff\Resources\RepeatingExpenses\RepeatingExpenseResource;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-28 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    ExpenseCategory::startListFor($this->gym);
});

it('lets an owner start, change and stop a repeating expense, showing when it comes next', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $rent = ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Rent)->sole();

    Livewire::test(ListRepeatingExpenses::class)
        ->callAction('start', [
            'expense_category_id' => $rent->id,
            'amount' => '15,000',
            'branch' => 'gym',
            'method' => 'bank_transfer',
            'day_of_month' => 1,
            'starts_on' => '2026-12-01',
            'payee' => 'Ato Kebede',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Repeating expense started.');

    $repeating = RepeatingExpense::query()->sole();

    Livewire::test(ListRepeatingExpenses::class)
        ->assertSee(['Rent', '15,000.00 ETB', '1 Dec 2026', 'Running'])
        ->callTableAction('change', $repeating, ['amount' => '16,000'])
        ->assertNotified('Repeating expense changed.')
        ->callTableAction('stop', $repeating)
        ->assertNotified('Repeating expense stopped.');

    expect($repeating->refresh()->amount->toDecimal())->toBe('16000.00')
        ->and($repeating->stopped_at)->not->toBeNull();
});

it('keeps repeating expenses from receptionists', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);

    $this->get(RepeatingExpenseResource::getUrl('index', tenant: $this->gym))->assertForbidden();
});
