<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-11-28 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    ExpenseCategory::startListFor($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->rent = ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Rent)->sole();
});

it('records an expense with its receipt, lists it with the total and voids it', function () {
    $owner = actingAsStaff($this->gym, StaffRole::Owner);

    $id = $this->post('/api/v1/organizations/demo-gym/expenses', [
        'expense_category_id' => $this->rent->id,
        'amount' => '4,000',
        'method' => PaymentMethod::BankTransfer->value,
        'paid_on' => '2026-11-27',
        'payee' => 'Landlord',
        'receipt' => UploadedFile::fake()->image('receipt.jpg'),
    ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.amount.amount_minor', 400000)
        ->assertJsonPath('data.branch', null)
        ->assertJsonPath('data.category.name', 'Rent')
        ->assertJsonPath('data.recorded_by.id', $owner->id)
        ->json('data.id');

    expect($this->getJson("/api/v1/organizations/demo-gym/expenses/{$id}")->json('data.receipt_url'))->not->toBeNull()
        ->and(ActivityRecord::query()->where('action', ActivityAction::ExpenseRecorded)->sole()->flagged)->toBeTrue();

    Expense::factory()->for($this->gym)->for($this->bole)->create(['amount' => Money::of('500'), 'paid_on' => '2026-11-20']);

    $this->getJson('/api/v1/organizations/demo-gym/expenses?from=2026-11-01&to=2026-11-28')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('totals.spent.amount_minor', 450000);

    $this->getJson('/api/v1/organizations/demo-gym/expenses?branch_id=gym')->assertJsonCount(1, 'data');

    $this->postJson("/api/v1/organizations/demo-gym/expenses/{$id}/void")->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/organizations/demo-gym/expenses/{$id}/void", ['reason' => 'Paid twice.'])
        ->assertOk()
        ->assertJsonPath('data.voided', true);

    $this->postJson("/api/v1/organizations/demo-gym/expenses/{$id}/void", ['reason' => 'Again.'])->assertUnprocessable();
    $this->getJson('/api/v1/organizations/demo-gym/expenses')->assertJsonPath('totals.spent.amount_minor', 50000);
});

it('refuses what the domain refuses, as a 422 on the field', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    $this->postJson('/api/v1/organizations/demo-gym/expenses', ['expense_category_id' => $this->rent->id, 'amount' => '100', 'method' => 'cash', 'paid_on' => '2026-11-29'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('paid_on');

    $this->post('/api/v1/organizations/demo-gym/expenses', [
        'expense_category_id' => $this->rent->id, 'amount' => '100', 'method' => 'cash',
        'receipt' => UploadedFile::fake()->createWithContent('receipt.jpg', '<?php echo 1;'),
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('receipt');

    expect(Expense::query()->count())->toBe(0);
});

it('keeps managers to their branches, and receptionists to their own drawer', function () {
    $atBole = Expense::factory()->for($this->gym)->for($this->bole)->create();
    $wholeGym = Expense::factory()->for($this->gym)->create(['branch_id' => null]);

    actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    $this->getJson('/api/v1/organizations/demo-gym/expenses')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/organizations/demo-gym/expenses/{$atBole->id}")->assertForbidden();
    $this->getJson("/api/v1/organizations/demo-gym/expenses/{$wholeGym->id}")->assertForbidden();
    $this->postJson('/api/v1/organizations/demo-gym/expenses', ['expense_category_id' => $this->rent->id, 'amount' => '100', 'method' => 'cash'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('branch_id');
    $this->postJson('/api/v1/organizations/demo-gym/expenses', ['expense_category_id' => $this->rent->id, 'amount' => '100', 'method' => 'cash', 'branch_id' => $this->main->id])
        ->assertCreated();

    actingAsStaff($this->gym, StaffRole::Receptionist);

    $this->getJson('/api/v1/organizations/demo-gym/expenses')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/organizations/demo-gym/expenses/{$atBole->id}")->assertForbidden();
    $this->getJson('/api/v1/organizations/demo-gym/expense-categories')->assertOk();
    $this->getJson('/api/v1/organizations/demo-gym/repeating-expenses')->assertForbidden();
});

it('lists the categories, and starts, lists and stops a repeating expense', function () {
    actingAsStaff($this->gym, StaffRole::Accountant);

    $this->getJson('/api/v1/organizations/demo-gym/expense-categories')
        ->assertOk()
        ->assertJsonCount(count(DefaultExpenseCategory::cases()), 'data')
        ->assertJsonFragment(['id' => $this->rent->id, 'name' => 'Rent', 'built_in' => true]);

    $this->postJson('/api/v1/organizations/demo-gym/repeating-expenses', ['expense_category_id' => $this->rent->id, 'amount' => '4,000', 'method' => 'bank_transfer', 'day_of_month' => 31])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('day_of_month');

    $id = $this->postJson('/api/v1/organizations/demo-gym/repeating-expenses', ['expense_category_id' => $this->rent->id, 'amount' => '4,000', 'method' => 'bank_transfer', 'day_of_month' => 1])
        ->assertCreated()
        ->assertJsonPath('data.next_on', '2026-12-01')
        ->assertJsonPath('data.branch', null)
        ->json('data.id');

    $this->getJson('/api/v1/organizations/demo-gym/repeating-expenses?stopped=0')->assertOk()->assertJsonCount(1, 'data');

    $this->postJson("/api/v1/organizations/demo-gym/repeating-expenses/{$id}/stop")
        ->assertOk()
        ->assertJsonPath('data.stopped', true)
        ->assertJsonPath('data.next_on', null);

    expect(RepeatingExpense::query()->running()->count())->toBe(0);
});
