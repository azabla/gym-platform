<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Payroll\PaidHow;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;

/*
 * Staff pay in the staff app (ADR 0080): the month, approving it, marking it
 * paid, and each person's own pay.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    ExpenseCategory::startListFor($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->owner->user->update(['name' => 'Yonas']);
    [$this->hana, $this->dawit] = Staff::factory()->for($this->gym)->count(2)->create(['role' => StaffRole::Receptionist])->all();
    $this->hana->user->update(['name' => 'Hana Girma']);
    $this->dawit->user->update(['name' => 'Dawit Bekele']);
    $this->hana->assignToBranches($this->main);
    $this->dawit->assignToBranches($this->bole);
    $this->november = CarbonImmutable::parse('2026-11-01');
    PayTerms::setFor($this->hana, PayBasis::Monthly, Money::of('8,000'), $this->november, true, true, $this->owner);

    $this->to = fn (string $name, array $parameters = []): string => route("api.v1.organizations.{$name}", ['organization' => $this->gym->slug, ...$parameters]);
    $this->hanaIn = fn (string $name, array $parameters = []): string => ($this->to)("staff-pay.{$name}", ['staff' => $this->hana->id, ...$parameters]);
    $this->transfer = ['month' => '2026-11', 'method' => 'bank_transfer', 'paid_on' => '2026-12-01', 'reference' => 'FT26335XYZ'];
});

it('lists what a month comes to, who has no pay set, by status and branch', function () {
    PayTerms::setFor($this->dawit, PayBasis::Monthly, Money::of('6,000'), $this->november, true, true, $this->owner);
    MonthPay::send($this->hana, $this->november, $this->owner);
    Sanctum::actingAs($this->owner->user);

    $this->getJson(($this->to)('staff-pay.index', ['month' => '2026-11']))->assertOk()
        ->assertJsonPath('month', '2026-11')
        ->assertJsonPath('totals.net.formatted', '14,000.00 ETB')
        ->assertJsonPath('data.*.staff.name', ['Dawit Bekele', 'Hana Girma'])
        ->assertJsonPath('data.*.status', ['preparing', 'waiting'])
        ->assertJsonPath('data.1.net.formatted', '8,000.00 ETB')
        ->assertJsonPath('data.1.needs_agreement_in_writing', false)
        ->assertJsonPath('not_set.*.name', ['Yonas']);
    $this->getJson(($this->to)('staff-pay.index', ['month' => '2026-11', 'status' => 'waiting']))
        ->assertJsonPath('data.*.staff.id', [$this->hana->id])
        ->assertJsonPath('totals.net.formatted', '8,000.00 ETB');
    $this->getJson(($this->to)('staff-pay.index', ['month' => '2026-11', 'branch_id' => $this->bole->id]))->assertJsonPath('data.*.staff.id', [$this->dawit->id]);
    $this->getJson(($this->to)('staff-pay.index', ['month' => '2027-01']))->assertJsonValidationErrorFor('month');
    $this->getJson(($this->to)('staff-pay.index', ['status' => 'late']))->assertJsonValidationErrorFor('status');
});

it('approves what the owner saw, and nothing that changed since', function () {
    Sanctum::actingAs($this->owner->user);
    MonthPay::addLine($this->hana, $this->november, PayLineKind::Addition, Money::of('500'), 'Holiday bonus', true, $this->owner);

    $this->postJson(($this->hanaIn)('approve'), ['month' => '2026-11', 'net' => '8000.00'])->assertJsonValidationErrorFor('net');
    $this->getJson(($this->hanaIn)('show', ['month' => '2026-11']))->assertOk()->assertJsonPath('data.status', 'preparing')->assertJsonPath('data.approved_by', null);

    $this->postJson(($this->hanaIn)('approve'), ['month' => '2026-11', 'net' => '8500.00'])->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.approved_by.name', 'Yonas')
        ->assertJsonPath('data.approved_at', '2026-12-02T10:00:00+03:00')
        ->assertJsonPath('data.lines.*.kind', ['salary', 'addition'])
        ->assertJsonPath('data.lines.1.note', 'Holiday bonus')
        ->assertJsonPath('data.lines.1.amount.amount_minor', 50000);
    $this->postJson(($this->hanaIn)('approve'), ['month' => '2026-11', 'net' => '8500.00'])->assertJsonValidationErrorFor('month');
});

it('asks for the person\'s written word when over a third is taken off', function () {
    MonthPay::addLine($this->hana, $this->november, PayLineKind::Deduction, Money::of('3,000'), 'Broken mirror', true, $this->owner);
    Sanctum::actingAs($this->owner->user);
    $approval = ['month' => '2026-11', 'net' => '5000'];

    $this->getJson(($this->hanaIn)('show', ['month' => '2026-11']))->assertJsonPath('data.needs_agreement_in_writing', true);
    $this->postJson(($this->hanaIn)('approve'), $approval)->assertJsonValidationErrorFor('agreed_in_writing');
    $this->postJson(($this->hanaIn)('approve'), [...$approval, 'agreed_in_writing' => true])->assertOk()->assertJsonPath('data.agreed_in_writing', true);
});

it('marks an approved month paid once, by an owner or accountant', function () {
    Sanctum::actingAs($this->owner->user);
    $this->postJson(($this->hanaIn)('mark-paid'), $this->transfer)->assertJsonValidationErrorFor('month');
    MonthPay::approve($this->hana, $this->november, Money::of('8,000'), false, $this->owner);
    actingAsStaff($this->gym, StaffRole::Accountant);

    $this->postJson(($this->hanaIn)('mark-paid'), ['month' => '2026-11'])->assertJsonValidationErrors(['method', 'paid_on']);
    $this->postJson(($this->hanaIn)('mark-paid'), [...$this->transfer, 'paid_on' => '2026-12-03'])->assertJsonValidationErrorFor('paid_on');
    $this->postJson(($this->hanaIn)('mark-paid'), [...$this->transfer, 'method' => 'chapa'])->assertJsonValidationErrorFor('method');
    $this->postJson(($this->hanaIn)('mark-paid'), $this->transfer)->assertOk()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.paid_on', '2026-12-01')
        ->assertJsonPath('data.method', 'bank_transfer')
        ->assertJsonPath('data.reference', 'FT26335XYZ');
    $this->postJson(($this->hanaIn)('mark-paid'), $this->transfer)->assertJsonValidationErrorFor('month');

    expect(Expense::query()->sole()->amount->equals(Money::of('8,000')))->toBeTrue();
});

it('gives everyone their own paid months, and nobody else\'s', function () {
    SalaryAdvance::give($this->hana, Money::of('2,000'), 2, PaidHow::of($this->gym, CarbonImmutable::parse('2026-12-01'), PaymentMethod::Cash), $this->owner);
    $pay = MonthPay::approve($this->hana, $this->november, MonthPay::query()->first()?->sheet()->net() ?? Money::of('8,000'), true, $this->owner);
    Sanctum::actingAs($this->hana->user);
    $this->getJson(($this->to)('my-pay.index'))->assertOk()->assertJsonPath('data', []);

    $pay->markPaid(PaidHow::of($this->gym, CarbonImmutable::parse('2026-12-01'), PaymentMethod::Telebirr, 'CJ12ABC34D'), $this->owner);

    $this->getJson(($this->to)('my-pay.index'))->assertOk()
        ->assertJsonPath('advance_left.formatted', '2,000.00 ETB')
        ->assertJsonPath('data.0.month', '2026-11')
        ->assertJsonPath('data.0.net.formatted', '8,000.00 ETB')
        ->assertJsonPath('data.0.method', 'telebirr')
        ->assertJsonPath('data.0.lines.0.kind', 'salary');
    $this->getJson(($this->hanaIn)('show', ['month' => '2026-11']))->assertForbidden();
    Sanctum::actingAs($this->dawit->user);
    $this->getJson(($this->to)('my-pay.index'))->assertJsonPath('data', [])->assertJsonPath('advance_left.amount_minor', 0);
});

it('keeps pay from managers, approving to owners, and other branches\' pay from an accountant', function () {
    PayTerms::setFor($this->dawit, PayBasis::Monthly, Money::of('6,000'), $this->november, true, true, $this->owner);
    $approval = ['month' => '2026-11', 'net' => '8000'];

    actingAsStaff($this->gym, StaffRole::Manager);
    $this->getJson(($this->to)('staff-pay.index'))->assertForbidden();
    $this->getJson(($this->hanaIn)('show'))->assertForbidden();
    $this->postJson(($this->hanaIn)('mark-paid'), $this->transfer)->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Accountant, $this->main);
    $this->getJson(($this->to)('staff-pay.index', ['month' => '2026-11']))->assertOk()->assertJsonPath('data.*.staff.id', [$this->hana->id]);
    $this->getJson(($this->to)('staff-pay.show', ['staff' => $this->dawit->id, 'month' => '2026-11']))->assertForbidden();
    $this->postJson(($this->hanaIn)('approve'), $approval)->assertForbidden();
});

it('still shows and pays someone archived in the month they left, and not after', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Africa/Addis_Ababa'));
    $this->hana->archive();
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    Sanctum::actingAs($this->owner->user);

    $november = $this->getJson(($this->hanaIn)('show', ['month' => '2026-11']))->assertOk()->assertJsonPath('data.staff.archived', true);
    $this->postJson(($this->hanaIn)('approve'), ['month' => '2026-11', 'net' => Money::ofMinor($november->json('data.net.amount_minor'))->toDecimal()])->assertOk();
    $this->postJson(($this->hanaIn)('mark-paid'), $this->transfer)->assertOk()->assertJsonPath('data.status', 'paid');
    $this->getJson(($this->hanaIn)('show', ['month' => '2026-12']))->assertNotFound();
});
