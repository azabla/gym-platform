<?php

declare(strict_types=1);

use App\Audiences\AudienceMembers;
use App\Dashboards\StaffDashboard;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\Reports;
use App\Filament\Staff\Resources\ClassPasses\ClassPassResource;
use App\Filament\Staff\Resources\Members\Pages\ListMembers;
use App\Filament\Staff\Resources\Memberships\MembershipResource;
use App\Filament\Staff\Resources\PaymentAgreements\Pages\ListPaymentAgreements;
use App\Filament\Staff\Resources\PaymentAgreements\PaymentAgreementResource;
use App\Filament\Staff\Widgets\MoneyOverview;
use App\Reports\LatePartsReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $plan = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('1000')]);
    $type = ClassPassType::factory()->for($this->gym)->create(['name' => 'Ten classes']);

    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma', 'phone' => '0911 22 33 44']);
    $this->abel = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Abel Tesfaye']);
    $this->selam = Member::factory()->for($this->bole, 'homeBranch')->create(['full_name' => 'Selam Bekele']);
    $sold = fn (Member $member): Membership => Membership::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
    $agreed = fn (Membership|ClassPass $sale, array $parts): PaymentAgreement => PaymentAgreement::factory()->about($sale)->withParts($parts)->create(['agreed_on' => '2026-12-01', 'agreed_by_staff_id' => $this->owner->id]);

    // At Main: Hana paid 400 of the 500 due on the 10th, and Abel's first part is due on the 30th.
    $hanas = $sold($this->hana);
    $this->late = $agreed($hanas, ['2026-12-10' => '500', '2027-01-10' => '500']);
    Payment::receive($hanas, Money::of('400'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-20'), $this->owner);
    $this->onTime = $agreed($sold($this->abel), ['2026-12-30' => '600', '2027-01-15' => '400']);

    // At Bole: Selam's class pass has had both parts due since the 5th and the 15th, and their membership's agreement was ended.
    $this->pass = ClassPass::factory()->create(['member_id' => $this->selam->id, 'class_pass_type_id' => $type->id, 'branch_id' => $this->bole->id, 'price' => Money::of('800')]);
    $this->longestLate = $agreed($this->pass, ['2026-12-05' => '300', '2026-12-15' => '500']);
    $this->ended = $agreed($sold($this->selam), ['2026-12-05' => '1000']);
    $this->ended->end($this->owner, 'Paying at the end of the month');
});

it('lists what members agreed to pay in parts, with what is late and due next', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListPaymentAgreements::class)
        ->assertCanSeeTableRecords([$this->ended, $this->longestLate, $this->onTime, $this->late], inOrder: true)
        ->assertTableColumnStateSet('for', 'Monthly', $this->late)
        ->assertTableColumnStateSet('for', 'Ten classes', $this->longestLate)
        ->assertTableColumnStateSet('next_due', '10 Dec 2026', $this->late)
        ->assertTableColumnStateSet('next_due', '30 Dec 2026', $this->onTime)
        ->assertTableColumnStateSet('next_due', null, $this->ended)
        ->assertTableColumnStateSet('branch', 'Main', $this->late)
        ->assertTableColumnStateSet('branch', 'Bole', $this->longestLate)
        ->assertSee([Money::of('100')->format(), Money::of('600')->format(), Money::of('800')->format()]);

    expect(PaymentAgreementResource::salesPageOf($this->late))->toBe(MembershipResource::getUrl('view', ['record' => $this->late->membership]))
        ->and(PaymentAgreementResource::salesPageOf($this->longestLate))->toBe(ClassPassResource::getUrl('view', ['record' => $this->pass]));
});

it('narrows the list by status, what it is for, branch and the days a part is due', function (string $filter, Closure $value, array $seen) {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $all = ['late', 'onTime', 'longestLate', 'ended'];

    Livewire::test(ListPaymentAgreements::class)
        ->filterTable($filter, $value->call($this))
        ->assertCanSeeTableRecords(array_map(fn (string $name): PaymentAgreement => $this->{$name}, $seen))
        ->assertCanNotSeeTableRecords(array_map(fn (string $name): PaymentAgreement => $this->{$name}, array_diff($all, $seen)));
})->with([
    'late' => ['status', fn () => 'late', ['late', 'longestLate']],
    'on time' => ['status', fn () => 'on_time', ['onTime']],
    'ended' => ['status', fn () => 'ended', ['ended']],
    'class passes' => ['for', fn () => 'class_pass', ['longestLate']],
    'a branch' => ['branch', fn () => $this->bole->id, ['longestLate', 'ended']],
    'due at the end of the year' => ['due', fn () => ['from' => '2026-12-25', 'to' => '2026-12-31'], ['onTime']],
    'due until the tenth' => ['due', fn () => ['from' => null, 'to' => '2026-12-10'], ['late', 'longestLate']],
]);

it('leaves out a part already paid when looking for the days one is due', function () {
    Payment::receive($this->late->membership, Money::of('100'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-20'), $this->owner);

    expect(PaymentAgreement::query()->withAPartToPayBetween(null, CarbonImmutable::parse('2026-12-10'))->pluck('id')->all())->toBe([$this->longestLate->id])
        ->and(PaymentAgreement::query()->withAPartToPayBetween(CarbonImmutable::parse('2027-01-10'), null)->pluck('id')->sort()->values()->all())->toBe([$this->late->id, $this->onTime->id]);
});

it('shows the desk the agreements of its branch, and trainers none', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    Livewire::test(ListPaymentAgreements::class)
        ->assertCanSeeTableRecords([$this->late, $this->onTime])
        ->assertCanNotSeeTableRecords([$this->longestLate, $this->ended]);

    actingAsStaffInPanel($this->gym, StaffRole::Trainer, $this->main);
    Livewire::test(ListPaymentAgreements::class)->assertForbidden();
});

it('looks standings up once for the page, however many agreements it shows', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $queriesOf = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ListPaymentAgreements::class)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $agreeMore = function (int $agreements): void {
        foreach (range(1, $agreements) as $ignored) {
            $member = Member::factory()->for($this->main, 'homeBranch')->create();
            $membership = Membership::factory()->create(['member_id' => $member->id, 'plan_id' => $this->late->membership->plan_id]);
            PaymentAgreement::factory()->about($membership)->withParts(['2026-12-28' => '1000'])->create(['agreed_by_staff_id' => $this->owner->id]);
        }
    };

    // The first look also makes the queries made once a process.
    $queriesOf();
    $agreeMore(1);
    $before = $queriesOf();
    $agreeMore(4);

    expect($queriesOf())->toBe($before);
});

it('counts what is late on the dashboard, at the staff member\'s branches', function () {
    $late = app(StaffDashboard::class)->lateParts($this->gym, null);
    expect($late['count'])->toBe(2)->and($late['amount']->toDecimal())->toBe('900.00');

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    Livewire::test(MoneyOverview::class)->assertSee(['Late parts', Money::of('100')->format(), 'On 1 sale paid in parts']);
});

it('finds the members late with a part, in the list and in an audience, but not for trainers', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main, $this->bole);
    Livewire::test(ListMembers::class)
        ->filterTable('late_with_a_part', true)
        ->assertCanSeeTableRecords([$this->hana, $this->selam])
        ->assertCanNotSeeTableRecords([$this->abel]);

    $rules = AudienceRules::fromArray(['late_with_a_part' => '1']);
    expect($rules->toArray())->toBe(['late_with_a_part' => true])
        ->and(AudienceMembers::matching($rules, $this->owner)->pluck('id')->sort()->values()->all())->toBe([$this->hana->id, $this->selam->id]);

    actingAsStaffInPanel($this->gym, StaffRole::Trainer, $this->main);
    Livewire::test(ListMembers::class)->assertTableFilterHidden('late_with_a_part');
});

it('lists late parts in a CSV, the longest late first', function () {
    $report = new LatePartsReport($this->gym);
    $rows = iterator_to_array($report->rows(), false);

    expect($report->headings())->toBe(['Member', 'Phone', 'Branch', 'For', 'Late since', 'Days late', 'Late', 'Still owed', 'Currency', 'Parts', 'Agreed on', 'Agreed by', 'Note'])
        ->and($rows)->toHaveCount(2)
        ->and(array_slice($rows[0], 0, 10))->toBe(['Selam Bekele', (string) $this->selam->phone, 'Bole', 'Ten classes', '2026-12-05', '15', '800.00', '800.00', 'ETB', '0 of 2 paid'])
        ->and($rows[1])->toBe(['Hana Girma', '+251911223344', 'Main', 'Monthly', '2026-12-10', '10', '100.00', '600.00', 'ETB', '0 of 2 paid', '2026-12-01', $this->owner->user->name, ''])
        ->and(array_column(iterator_to_array((new LatePartsReport($this->gym, [$this->main->id]))->rows(), false), 0))->toBe(['Hana Girma']);

    actingAsStaffInPanel($this->gym, StaffRole::Accountant);
    Livewire::test(Reports::class)->assertSee('Late parts');
});
