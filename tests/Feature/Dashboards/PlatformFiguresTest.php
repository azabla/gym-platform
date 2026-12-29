<?php

declare(strict_types=1);

use App\Dashboards\GymsByMonth;
use App\Dashboards\PlatformIncome;
use App\Domains\Attendance\Enums\CheckInDenial;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\PlatformBilling\Enums\GymPaymentMethod;
use App\Domains\PlatformBilling\ExtraTerms;
use App\Domains\PlatformBilling\Models\GymExtra;
use App\Domains\PlatformBilling\Models\GymInvoice;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Filament\Admin\Pages\GymUsePage;
use App\Filament\Admin\Widgets\ExpectedIncome;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * The platform's own figures: income, gyms joining and leaving, and how much
 * they use it (ADR 0083).
 */

beforeEach(function () {
    Notification::fake();
    $this->at = fn (string $moment) => $this->travelTo(CarbonImmutable::parse($moment, 'Africa/Addis_Ababa'));
    ($this->at)('2026-12-10 10:00');
    $this->admin = User::factory()->create();
    $this->admin->makePlatformAdmin();
    $this->starter = PlatformPlan::factory()->including([Feature::Shop], [Limit::Members->value => 5])->create([
        'name' => 'Starter', 'monthly_price' => Money::of('1,000'), 'extra_branch_price' => Money::of('200'), 'discount_12_months' => 10,
    ]);
    $this->premium = PlatformPlan::factory()->create(['name' => 'Premium', 'monthly_price' => Money::of('4,000'), 'extra_branch_price' => Money::zero()]);
    $this->gym = function (string $name, ?PlatformPlan $plan = null, int $trialDays = 0, int $months = 1, int $branches = 1): Organization {
        $gym = Organization::factory()->create(['name' => $name, 'timezone' => 'Africa/Addis_Ababa']);
        app(CurrentOrganization::class)->run($gym, function () use ($gym, $plan, $trialDays, $months, $branches): void {
            Branch::factory()->for($gym)->count($branches)->create();

            if ($plan !== null) {
                GymSubscription::start($gym, new SubscriptionTerms($plan, monthsPerInvoice: $months), trialDays: $trialDays);
            }
        });

        return $gym;
    };
    $this->checkIns = function (Organization $gym, string $day, int $count, bool $allowed = true): void {
        app(CurrentOrganization::class)->run($gym, function () use ($gym, $day, $count, $allowed): void {
            $branch = Branch::query()->firstOrFail();
            $member = Member::query()->first() ?? Member::factory()->for($branch, 'homeBranch')->create(['full_name' => 'Hana Girma']);
            $factory = CheckIn::factory()->for($member)->for($branch)->count($count);
            ($allowed ? $factory : $factory->denied(CheckInDenial::OutsideHours))->create(['checked_in_at' => CarbonImmutable::parse($day, $gym->timezone)->utc()]);
        });
    };
});

it('adds up what gyms paid by month, 12 months back', function () {
    $gym = ($this->gym)('Demo Gym', $this->starter);
    $pay = function (string $amount, string $paidOn): void {
        GymInvoice::query()->acrossOrganizations()->firstOrFail()->recordPayment(Money::of($amount), GymPaymentMethod::Cash, null, CarbonImmutable::parse($paidOn), $this->admin);
    };
    GymInvoice::issueNext($gym);
    $pay('100', '2025-12-31');
    $pay('200', '2026-01-01');
    $pay('300', '2026-11-30');
    $pay('150', '2026-12-01');
    $pay('50', '2026-12-10');

    $months = app(PlatformIncome::class)->collectedByMonth();

    expect($months)->toHaveCount(12)
        ->and(array_map(fn (array $month): string => $month['month']->format('Y-m').' '.$month['collected']->toDecimal(), [$months[0], $months[1], $months[10], $months[11]]))
        ->toBe(['2026-01 200.00', '2026-02 0.00', '2026-11 300.00', '2026-12 200.00']);
});

it('expects each month what paying gyms\' plans and extras come to', function () {
    $one = ($this->gym)('One', $this->starter, branches: 3);
    ($this->gym)('Two', $this->starter, months: 12);
    $premium = ($this->gym)('Three', $this->premium);
    ($this->gym)('On trial', $this->premium, trialDays: 30);
    ($this->gym)('Paused', $this->premium)->suspend($this->admin, 'Unpaid.');
    ($this->gym)('Closed', $this->premium)->close($this->admin, 'Sold.');
    ($this->gym)('Not billed');
    GymExtra::give($one, ExtraTerms::feature(Feature::Classes, monthlyPrice: Money::of('300')), 'Promised.', $this->admin);
    GymExtra::give($one, ExtraTerms::more(Limit::Members, 5, monthlyPrice: Money::of('100')), 'Promised.', $this->admin);
    GymExtra::give($one, ExtraTerms::feature(Feature::Training), 'Free.', $this->admin);

    DB::enableQueryLog();
    $expected = app(PlatformIncome::class)->expectedEachMonth();
    expect(DB::getQueryLog())->toHaveCount(5);

    expect(array_map(fn (array $plan): array => [$plan['plan'], $plan['gyms'], $plan['amount']->toDecimal()], $expected['plans']))->toBe([['Premium', 1, '4000.00'], ['Starter', 2, '2300.00']])
        ->and([$expected['extras']['gyms'], $expected['extras']['amount']->toDecimal()])->toBe([1, '400.00'])
        ->and($expected['total']->toDecimal())->toBe('6700.00');

    actingAsPlatformAdminInPanel();
    Livewire::test(ExpectedIncome::class)->assertSeeInOrder(['Premium', '4,000.00 ETB', 'Starter', '2,300.00 ETB', 'Extras', '400.00 ETB', 'Total', '6,700.00 ETB']);
});

it('counts gyms opened, beginning to pay, paused and closed by month', function () {
    ($this->at)('2026-10-31 23:30');
    $tried = ($this->gym)('Tried it', $this->starter, trialDays: 5);
    $straight = ($this->gym)('No trial', $this->starter);
    GymInvoice::issueNext($tried);
    GymInvoice::issueNext($straight);
    ($this->at)('2026-11-10 10:00');
    foreach (GymInvoice::query()->acrossOrganizations()->get() as $invoice) {
        $invoice->recordPayment(Money::of('10'), GymPaymentMethod::Cash, null, CarbonImmutable::parse('2026-11-08'), $this->admin);
        $invoice->recordPayment(Money::of('10'), GymPaymentMethod::Cash, null, CarbonImmutable::parse('2026-11-09'), $this->admin);
    }
    $straight->suspend($this->admin, 'Unpaid.');
    $straight->resume($this->admin);
    $straight->refresh()->suspend($this->admin, 'Again.');
    ($this->at)('2026-12-01 00:30');
    $straight->refresh()->close($this->admin, 'Sold.');

    $months = array_slice(app(GymsByMonth::class)->of(), -3);

    expect(array_map(fn (array $month): array => array_slice(array_values($month), 1), $months))->toBe([[2, 0, 0, 0], [0, 1, 1, 0], [0, 0, 0, 1]]);
});

it('shows every admin how much gyms use it, and the ones gone quiet or near a limit, never who came', function () {
    ($this->at)('2026-10-01 10:00');
    $busy = ($this->gym)('Busy', $this->starter);
    $quiet = ($this->gym)('Quiet', $this->premium);
    $paused = ($this->gym)('Paused', $this->premium);
    $closed = ($this->gym)('Shut', $this->premium);
    ($this->at)('2026-12-10 10:00');
    $new = ($this->gym)('Brand new', $this->premium);
    $paused->suspend($this->admin, 'Unpaid.');
    $closed->close($this->admin, 'Sold.');
    ($this->checkIns)($busy, '2026-12-10 07:00', 1);
    ($this->checkIns)($busy, '2026-11-11 00:10', 2);
    ($this->checkIns)($busy, '2026-11-10 23:50', 1);
    ($this->checkIns)($busy, '2026-10-12 00:10', 1);
    ($this->checkIns)($busy, '2026-10-11 23:50', 7);
    ($this->checkIns)($quiet, '2026-11-20 07:00', 1);
    ($this->checkIns)($quiet, '2026-12-09 07:00', 1, false);
    app(CurrentOrganization::class)->run($busy, fn () => Member::factory()->count(4)->for(Branch::query()->firstOrFail(), 'homeBranch')->create()->each(fn (Member $member) => Membership::factory()->for($member)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31'])));
    actingAsPlatformAdminInPanel(PlatformRole::Support);

    Livewire::test(GymUsePage::class)
        ->assertCanSeeTableRecords([$busy, $quiet, $paused, $new])
        ->assertCanNotSeeTableRecords([$closed])
        ->assertTableColumnStateSet('check_ins', 3, $busy)
        ->assertTableColumnStateSet('change', '+50%', $busy)
        ->assertTableColumnStateSet('change', 'New', $quiet)
        ->assertTableColumnStateSet('near_a_limit', ['Members 4 of 5'], $busy)
        ->assertDontSee('Hana Girma')
        ->filterTable('gone_quiet')
        ->assertCanSeeTableRecords([$quiet])
        ->assertCanNotSeeTableRecords([$busy, $paused, $new])
        ->removeTableFilter('gone_quiet')
        ->filterTable('near_a_limit')
        ->assertCanSeeTableRecords([$busy])
        ->assertCanNotSeeTableRecords([$quiet, $paused, $new]);
});
