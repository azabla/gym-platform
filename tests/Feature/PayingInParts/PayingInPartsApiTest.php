<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\AgreementLimits;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->plan = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('1000')]);
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->monthly = Membership::factory()->create(['member_id' => $this->hana->id, 'plan_id' => $this->plan->id]);
    $this->staffRoute = fn (string $name, array $parameters = []): string => route("api.v1.organizations.{$name}", ['organization' => 'demo-gym', ...$parameters]);
    $this->halves = ['parts' => [['due_on' => '2026-12-10', 'amount' => '500'], ['due_on' => '2026-12-31', 'amount' => '500']]];
    $this->inHalves = fn (Membership|TrainingPack|ClassPass $sale): PaymentAgreement => PaymentAgreement::factory()->about($sale)
        ->withParts(['2026-12-10' => '500', '2026-12-31' => '500'])
        ->create(['agreed_on' => '2026-12-10', 'agreed_by_staff_id' => $this->owner->id]);
});

it('agrees parts for a membership at the desk, and shows them with what is due now', function () {
    $receptionist = actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $this->getJson(($this->staffRoute)('memberships.show', ['membership' => $this->monthly->id]))
        ->assertOk()
        ->assertJsonPath('data.parts', [])
        ->assertJsonPath('data.agreement', null)
        ->assertJsonPath('data.due_now.amount_minor', 100000);

    $this->postJson(($this->staffRoute)('memberships.agreement.store', ['membership' => $this->monthly->id]), [...$this->halves, 'note' => 'Pays after payday'])
        ->assertCreated()
        ->assertJsonPath('data.agreement.status', 'on_time')
        ->assertJsonPath('data.agreement.agreed_on', '2026-12-10')
        ->assertJsonPath('data.agreement.agreed_by.id', $receptionist->id)
        ->assertJsonPath('data.agreement.note', 'Pays after payday')
        ->assertJsonPath('data.due_now.amount_minor', 50000)
        ->assertJsonPath('data.parts.*.due_on', ['2026-12-10', '2026-12-31'])
        ->assertJsonPath('data.parts.*.status', ['due_today', 'upcoming']);

    Payment::receive($this->monthly, Money::of('700'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-10'), $receptionist);

    $this->getJson(($this->staffRoute)('members.memberships.index', ['member' => $this->hana->id]))
        ->assertJsonPath('data.0.parts.*.status', ['paid', 'upcoming'])
        ->assertJsonPath('data.0.parts.*.owed.amount_minor', [0, 30000])
        ->assertJsonPath('data.0.due_now.amount_minor', 30000);
});

it('refuses parts past the gym\'s limits at the desk, which a manager may agree', function () {
    $agree = fn (array $parts) => $this->postJson(($this->staffRoute)('memberships.agreement.store', ['membership' => $this->monthly->id]), ['parts' => $parts]);
    $late = [['due_on' => '2026-12-10', 'amount' => '500'], ['due_on' => '2027-02-10', 'amount' => '500']];
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $agree($late)->assertUnprocessable()->assertJsonValidationErrors(['parts' => 'The last part can be due on 9 Jan 2027 at the latest.']);
    $agree([['due_on' => '2026-12-10', 'amount' => '400'], ['due_on' => '2026-12-31', 'amount' => '500']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['parts' => 'The parts add up to 900.00 ETB, but 1,000.00 ETB is owed.']);
    $agree([['due_on' => 'tomorrow', 'amount' => 'half']])->assertUnprocessable()->assertJsonValidationErrors(['parts.0.due_on', 'parts.0.amount']);
    expect(PaymentAgreement::query()->exists())->toBeFalse();

    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    $agree($late)->assertCreated();
});

it('ends the parts agreed, for owners and managers with a reason', function () {
    ($this->inHalves)($this->monthly);
    $end = fn (array $data) => $this->postJson(($this->staffRoute)('memberships.agreement.end', ['membership' => $this->monthly->id]), $data);

    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $end(['reason' => 'Paying at once'])->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    $end([])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    $end(['reason' => 'Paying at once'])->assertOk()->assertJsonPath('data.agreement', null)->assertJsonPath('data.due_now.amount_minor', 100000);
    $end(['reason' => 'Again'])->assertUnprocessable()->assertJsonValidationErrors(['agreement' => 'No parts are agreed on this.']);
});

it('agrees and ends parts for training and class passes at the staff member\'s branches', function (string $kind, Closure $sell) {
    $sale = $sell->call($this);
    $parameter = str_replace('-', '_', $kind === 'class-passes' ? 'class-pass' : 'training-pack');

    actingAsStaff($this->gym, StaffRole::Manager, $this->bole);
    $this->postJson(($this->staffRoute)("{$kind}.agreement.store", [$parameter => $sale->id]), $this->halves)->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    $this->postJson(($this->staffRoute)("{$kind}.agreement.store", [$parameter => $sale->id]), $this->halves)
        ->assertCreated()
        ->assertJsonPath('data.due_now.amount_minor', 50000)
        ->assertJsonPath('data.parts.*.status', ['due_today', 'upcoming']);
    $this->getJson(($this->staffRoute)("{$kind}.index", ['member_id' => $this->hana->id]))->assertJsonPath('data.0.agreement.status', 'on_time');
    $this->postJson(($this->staffRoute)("{$kind}.agreement.end", [$parameter => $sale->id]), ['reason' => 'Paying at once'])
        ->assertOk()
        ->assertJsonPath('data.parts', []);
})->with([
    'training' => ['training-packs', fn (): TrainingPack => TrainingPack::factory()->create(['member_id' => $this->hana->id, 'branch_id' => $this->main->id, 'price' => Money::of('1000')])],
    'a class pass' => ['class-passes', fn (): ClassPass => ClassPass::factory()->create(['member_id' => $this->hana->id, 'branch_id' => $this->main->id, 'price' => Money::of('1000')])],
]);

it('looks the parts up once for a list, however many memberships it holds', function () {
    actingAsStaff($this->gym, StaffRole::Owner);
    ($this->inHalves)($this->monthly);
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson(($this->staffRoute)('members.memberships.index', ['member' => $this->hana->id]))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $queries();
    $one = $queries();

    foreach (['2027-02-01', '2027-04-01', '2027-06-01'] as $startsOn) {
        ($this->inHalves)(Membership::factory()->create(['member_id' => $this->hana->id, 'plan_id' => $this->plan->id, 'starts_on' => $startsOn, 'ends_on' => CarbonImmutable::parse($startsOn)->addDays(29)->toDateString()]));
    }

    expect($queries())->toBe($one);
});

it('tells the desk what is late when the member checks in, and trainers nothing', function () {
    ($this->inHalves)($this->monthly);
    $checkIn = fn () => $this->postJson(($this->staffRoute)('members.check-ins.store', ['member' => $this->hana->id]), ['branch_id' => $this->main->id])->assertOk()->assertJsonPath('data.decision', 'allow');

    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $checkIn()->assertJsonPath('data.late', []);

    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Africa/Addis_Ababa'));
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $checkIn()
        ->assertJsonCount(1, 'data.late')
        ->assertJsonPath('data.late.0.for', 'Monthly')
        ->assertJsonPath('data.late.0.membership_id', $this->monthly->id)
        ->assertJsonPath('data.late.0.amount.amount_minor', 50000)
        ->assertJsonPath('data.late.0.due_on', '2026-12-10');
    $this->getJson(($this->staffRoute)('check-ins.index'))->assertJsonMissingPath('data.0.late');

    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    actingAsStaff($this->gym, StaffRole::Trainer, $this->main);
    $checkIn()->assertJsonPath('data.late', null);
    $this->getJson(($this->staffRoute)('memberships.show', ['membership' => $this->monthly->id]))->assertJsonPath('data.parts', null)->assertJsonPath('data.agreement', null);
});

it('lets owners set what the desk may agree in the settings', function () {
    $change = fn (array $limits) => $this->patchJson(($this->staffRoute)('settings.update'), ['pay_in_parts' => $limits]);

    actingAsStaff($this->gym, StaffRole::Manager);
    $change(['most_parts' => 6])->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Owner);
    $change(['most_parts' => 6])->assertOk()->assertJsonPath('data.pay_in_parts', ['most_parts' => 6, 'most_days' => 30]);
    $change(['most_parts' => 0, 'most_days' => 60])->assertOk()->assertJsonPath('data.pay_in_parts', ['most_parts' => 0, 'most_days' => 60]);
    $change(['most_parts' => 13, 'most_days' => 0])->assertUnprocessable()->assertJsonValidationErrors(['pay_in_parts.most_parts', 'pay_in_parts.most_days']);
    expect(AgreementLimits::of($this->gym)->most_days)->toBe(60);
});

it('shows late parts on the dashboard and as a CSV, for the roles that see money', function () {
    ($this->inHalves)($this->monthly);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Africa/Addis_Ababa'));

    actingAsStaff($this->gym, StaffRole::Accountant);
    $this->getJson(($this->staffRoute)('dashboard'))
        ->assertOk()
        ->assertJsonPath('data.money.late_parts.count', 1)
        ->assertJsonPath('data.money.late_parts.amount.amount_minor', 50000);
    $rows = csvRowsOf($this->get(($this->staffRoute)('reports.late-parts'))->assertOk());
    expect($rows)->toHaveCount(2)->and($rows[1][0])->toBe('Hana Girma');
    expect(csvRowsOf($this->get(($this->staffRoute)('reports.late-parts', ['branch_id' => $this->bole->id]))->assertOk()))->toHaveCount(1);

    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $this->getJson(($this->staffRoute)('reports.late-parts'))->assertForbidden();
});
