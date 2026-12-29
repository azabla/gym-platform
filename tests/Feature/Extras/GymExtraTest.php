<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\Models\PlatformActivity;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\PlatformBilling\ExtraTerms;
use App\Domains\PlatformBilling\Models\GymExtra;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\PlanMove;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\PlatformPlanPage;
use App\Notifications\GymBillNotification;
use App\Notifications\GymTrialEndsSoon;
use App\Notifications\MessageText;
use App\Notifications\PlatformExtraEnds;
use App\Notifications\PlatformExtraGiven;
use App\Reports\PlatformLogText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * What the platform gives one gym on top of its plan (ADR 0083).
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->admin = User::factory()->create(['name' => 'Selam']);
    $this->admin->makePlatformAdmin();
    $this->plan = PlatformPlan::factory()->including([Feature::Shop], [Limit::Members->value => 100, Limit::Branches->value => 1])->create(['name' => 'Starter']);
    $this->start = fn (Organization $gym, int $trialDays = 0): GymSubscription => app(CurrentOrganization::class)->run($gym, fn (): GymSubscription => GymSubscription::start($gym, new SubscriptionTerms($this->plan), trialDays: $trialDays));
    $this->day = fn (string $day): CarbonImmutable => CarbonImmutable::parse($day);
    $this->on = function (string $day): void {
        $this->travelTo(CarbonImmutable::parse($day.' 10:00', 'Africa/Addis_Ababa'));
        app(Packages::class)->forget();
    };
    $this->text = fn (GymBillNotification $message, string $part, string $language = 'en'): string => MessageText::forStaff($message->databaseType($this->owner), $part, [...$message->toArray($this->owner)['details'], 'gym' => 'Demo Gym'], $language);
});

it('opens a feature at once, for that gym only, until its last day', function () {
    $other = Organization::factory()->create();
    ($this->start)($this->gym);
    ($this->start)($other);
    $packages = app(Packages::class);
    expect($packages->includes(Feature::Classes))->toBeFalse();

    GymExtra::give($this->gym, ExtraTerms::feature(Feature::Classes, ($this->day)('2026-12-31')), 'Promised.', $this->admin);

    expect($packages->includes(Feature::Classes))->toBeTrue()
        ->and($packages->of()->endOf(Feature::Classes)?->toDateString())->toBe('2026-12-31')
        ->and($packages->includes(Feature::Classes, $other))->toBeFalse();

    ($this->on)('2026-12-31');
    expect($packages->includes(Feature::Classes))->toBeTrue();
    ($this->on)('2027-01-01');
    expect($packages->includes(Feature::Classes))->toBeFalse()
        ->and($packages->lastDayOf(Feature::Classes)?->toDateString())->toBe('2026-12-31');
});

it('says no end for a feature given with none', function () {
    ($this->start)($this->gym, 10);
    GymExtra::give($this->gym, ExtraTerms::feature(Feature::Classes), 'Promised.', $this->admin);

    expect(app(Packages::class)->of()->endOf(Feature::Classes))->toBeNull()
        ->and(app(Packages::class)->of()->endOf(Feature::Training)?->toDateString())->toBe('2026-12-19');
});

it('gives room for more, adding extras up', function () {
    ($this->start)($this->gym);
    Branch::factory()->for($this->gym)->create();
    expect(fn () => app(Packages::class)->requireRoomFor(Limit::Branches))->toThrow(NotInPackage::class);

    GymExtra::give($this->gym, ExtraTerms::more(Limit::Branches, 1, ($this->day)('2026-12-20')), 'A second branch.', $this->admin);
    GymExtra::give($this->gym, ExtraTerms::more(Limit::Members, 50), 'Growing.', $this->admin);
    GymExtra::give($this->gym, ExtraTerms::more(Limit::Members, 25), 'Growing more.', $this->admin);

    app(Packages::class)->requireRoomFor(Limit::Branches);
    expect(app(Packages::class)->of()->limitOf(Limit::Members))->toBe(175)
        ->and(app(Packages::class)->of()->limitOf(Limit::Staff))->toBeNull();

    ($this->on)('2026-12-21');
    expect(app(Packages::class)->of()->limitOf(Limit::Branches))->toBe(1);
});

it('refuses what the gym has anyway, a day gone by, no reason, and a gym not billed or closed', function () {
    $give = fn (ExtraTerms $terms, string $reason = 'Because.') => fn () => GymExtra::give($this->gym, $terms, $reason, $this->admin);

    expect($give(ExtraTerms::feature(Feature::Classes)))->toThrow(BillingRefused::class, 'isn\'t billed');
    ($this->start)($this->gym);
    expect($give(ExtraTerms::feature(Feature::Shop)))->toThrow(BillingRefused::class, 'includes this already')
        ->and($give(ExtraTerms::more(Limit::Staff, 5)))->toThrow(BillingRefused::class, 'includes this already')
        ->and($give(ExtraTerms::feature(Feature::Classes, ($this->day)('2026-12-09'))))->toThrow(BillingRefused::class, 'before today')
        ->and($give(ExtraTerms::feature(Feature::Classes), ' '))->toThrow(BillingRefused::class, 'Say why')
        ->and(fn () => ExtraTerms::more(Limit::Members, 0))->toThrow(InvalidArgumentException::class);

    $give(ExtraTerms::feature(Feature::Classes))();
    expect($give(ExtraTerms::feature(Feature::Classes)))->toThrow(BillingRefused::class, 'as an extra already');

    $this->gym->close($this->admin, 'Sold.');
    expect($give(ExtraTerms::feature(Feature::Training)))->toThrow(BillingRefused::class)
        ->and(GymExtra::query()->count())->toBe(1);
});

it('is extended to a later day or no end, and ended at once', function () {
    ($this->start)($this->gym);
    $extra = GymExtra::give($this->gym, ExtraTerms::feature(Feature::Classes, ($this->day)('2026-12-20')), 'Promised.', $this->admin);

    expect(fn () => $extra->extend(($this->day)('2026-12-20'), $this->admin))->toThrow(BillingRefused::class);
    $extra->extend(($this->day)('2027-01-20'), $this->admin);
    $extra->extend(null, $this->admin);
    expect($extra->refresh()->ends_on)->toBeNull()
        ->and(fn () => $extra->extend(($this->day)('2027-02-20'), $this->admin))->toThrow(BillingRefused::class);

    ($this->on)('2026-12-15');
    $extra->end('They moved.', $this->admin);

    expect($extra->refresh()->ends_on?->toDateString())->toBe('2026-12-14')
        ->and(app(Packages::class)->includes(Feature::Classes))->toBeFalse()
        ->and(fn () => $extra->end('Again.', $this->admin))->toThrow(BillingRefused::class, 'already ended');
});

it('writes in the admin log what was given, extended and ended', function () {
    ($this->start)($this->gym);
    $extra = GymExtra::give($this->gym, ExtraTerms::more(Limit::Members, 50, ($this->day)('2026-12-20'), Money::of('300')), 'Promised.', $this->admin);
    $extra->extend(null, $this->admin);
    $extra->end('They moved.', $this->admin);

    $lines = PlatformActivity::query()->whereIn('action', [PlatformAction::ExtraGiven, PlatformAction::ExtraExtended, PlatformAction::ExtraEnded])->orderBy('id')->get();

    expect($lines->map(fn (PlatformActivity $line): string => PlatformLogText::of($line))->all())->toBe([
        'Members: 50 more · until 20 Dec 2026 · 300.00 ETB a month · Promised.',
        'Members: 50 more: no end (was 20 Dec 2026)',
        'Members: 50 more: last day 9 Dec 2026 (was no end) · They moved.',
    ]);
});

it('counts an extra when the gym moves to another plan', function () {
    ($this->start)($this->gym);
    $bigger = PlatformPlan::factory()->including([Feature::Training])->create();
    GymExtra::give($this->gym, ExtraTerms::feature(Feature::Classes), 'Promised.', $this->admin);
    GymExtra::give($this->gym, ExtraTerms::feature(Feature::Leads, ($this->day)('2026-12-25')), 'A try.', $this->admin);

    $move = PlanMove::of($this->gym, $bigger);

    expect($move->opens)->toBe([Feature::Training])
        ->and(array_map(fn (?CarbonImmutable $day): ?string => $day?->toDateString(), $move->ends))->toBe(['shop' => '2026-12-10', 'leads' => '2026-12-25']);
});

it('can be switched off by the owners like anything in the plan', function () {
    ($this->start)($this->gym);
    GymExtra::give($this->gym, ExtraTerms::feature(Feature::Classes), 'Promised.', $this->admin);
    HiddenFeature::setTo($this->gym, [Feature::Classes], $this->owner);

    expect(app(Packages::class)->includes(Feature::Classes))->toBeFalse()
        ->and(app(Packages::class)->isHidden(Feature::Classes))->toBeTrue();
});

it('isn\'t missed when the trial ends', function () {
    $this->plan->change([], [Feature::Shop, ...array_filter(Feature::cases(), fn (Feature $feature): bool => ! in_array($feature, [Feature::Classes, Feature::Shop], true))], [Limit::Members->value => 100, Limit::Branches->value => 1]);
    Branch::factory()->for($this->gym)->count(2)->create();
    ($this->start)($this->gym, 3);
    GymExtra::give($this->gym, ExtraTerms::feature(Feature::Classes), 'Promised.', $this->admin);
    GymExtra::give($this->gym, ExtraTerms::more(Limit::Branches, 1), 'Promised.', $this->admin);

    $this->artisan('platform-billing:run')->assertSuccessful();

    Notification::assertNotSentTo($this->owner, GymTrialEndsSoon::class);
});

it('tells the owners when one is given, with its terms, in their language', function () {
    ($this->start)($this->gym);
    GymExtra::give($this->gym, ExtraTerms::more(Limit::Members, 50, ($this->day)('2026-12-31'), Money::of('300')), 'Promised.', $this->admin);

    Notification::assertSentTo($this->owner, PlatformExtraGiven::class, function (PlatformExtraGiven $message): bool {
        expect(($this->text)($message, 'sms'))->toBe('Demo Gym: the platform added Members: 50 more on top of your plan. Until 31 December 2026. 300.00 ETB a month, from your next invoice.')
            ->and(($this->text)($message, 'body', 'am'))->toContain('አባላት፦ 50 ተጨማሪ')->not->toContain('Members')->not->toContain(':');

        return true;
    });
});

it('tells the owners once, three days before one ends, and at once when it is ended early', function () {
    ($this->start)($this->gym);
    GymExtra::give($this->gym, ExtraTerms::feature(Feature::Classes, ($this->day)('2026-12-20')), 'Promised.', $this->admin);
    GymExtra::give($this->gym, ExtraTerms::feature(Feature::Leads, ($this->day)('2026-12-12')), 'Too short to say it twice.', $this->admin);
    $lasting = GymExtra::give($this->gym, ExtraTerms::feature(Feature::Training), 'Promised.', $this->admin);

    ($this->on)('2026-12-12');
    $this->artisan('platform-billing:run');
    ($this->on)('2026-12-16');
    $this->artisan('platform-billing:run');
    Notification::assertNotSentTo($this->owner, PlatformExtraEnds::class);

    ($this->on)('2026-12-17');
    $this->artisan('platform-billing:run');
    ($this->on)('2026-12-18');
    $this->artisan('platform-billing:run');
    Notification::assertSentToTimes($this->owner, PlatformExtraEnds::class, 1);
    Notification::assertSentTo($this->owner, PlatformExtraEnds::class, fn (PlatformExtraEnds $message): bool => str_starts_with(($this->text)($message, 'sms'), 'Demo Gym: Group classes, added on top of your plan, ends on 20 December 2026.'));

    actingAsOrganization($this->gym);
    $lasting->end('They moved.', $this->admin);
    Notification::assertSentTo($this->owner, PlatformExtraEnds::class, fn (PlatformExtraEnds $message): bool => str_contains(($this->text)($message, 'sms'), 'ended what it had added on top of your plan: Personal training.'));
});

it('says nothing before one ends that the plan includes by now', function () {
    ($this->start)($this->gym);
    GymExtra::give($this->gym, ExtraTerms::feature(Feature::Classes, ($this->day)('2026-12-20')), 'Promised.', $this->admin);
    GymSubscription::of($this->gym)->change(new SubscriptionTerms(PlatformPlan::factory()->create()), $this->admin);

    ($this->on)('2026-12-18');
    $this->artisan('platform-billing:run');

    Notification::assertNotSentTo($this->owner, PlatformExtraEnds::class);
});

it('shows owners their extras on Platform plan', function () {
    ($this->start)($this->gym);
    GymExtra::give($this->gym, ExtraTerms::more(Limit::Members, 50, ($this->day)('2026-12-31'), Money::of('300')), 'Between admins.', $this->admin);
    GymExtra::give($this->gym, ExtraTerms::feature(Feature::Classes), 'Between admins.', $this->admin);
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(PlatformPlanPage::class)
        ->assertSeeInOrder(['Added on top of your plan', 'Members: 50 more', 'Until 31 December 2026', '300.00 ETB a month', 'Group classes', 'No end date', 'Free'])
        ->assertSee('0 of 150')
        ->assertDontSee('Between admins.');
});
