<?php

declare(strict_types=1);

use App\Domains\Activity\Models\PlatformActivity;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Notifications\SignInCodeNotification;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Notifications\Sms\GymSmsCounts;
use App\Domains\Notifications\Sms\SmsSender;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\IncludedInPlan;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\PlatformBilling\ExtraTerms;
use App\Domains\PlatformBilling\Models\GymExtra;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Filament\Admin\Resources\PlatformPlans\Pages\EditPlatformPlan;
use App\Filament\Staff\Resources\Leads\Pages\ViewLead;
use App\Notifications\GymSmsAllowance;
use App\Notifications\LeadText;
use App\Notifications\MemberErasureScheduled;
use App\Reports\PlatformLogText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * How many SMS a month a gym's platform plan allows, and what is held past
 * it (ADR 0084).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:30', 'Africa/Addis_Ababa'));
    $this->texts = new class implements SmsSender
    {
        /** @var list<string> */
        public array $sent = [];

        public function send(PhoneNumber $to, string $message): void
        {
            $this->sent[] = $message;
        }
    };
    app()->instance(SmsSender::class, $this->texts);
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym', 'slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->plan = PlatformPlan::factory()->including(Feature::cases(), [Limit::Sms->value => 3])->create(['name' => 'Starter']);
    $this->lead = Lead::factory()->for($this->gym)->create();
    $this->isBilled = fn (?int $trialDays = null) => GymSubscription::start($this->gym, new SubscriptionTerms($this->plan), ...($trialDays === null ? [] : ['trialDays' => $trialDays]));
    $this->text = function (string $text = 'Hello.'): bool {
        $before = count($this->texts->sent);
        $this->lead->notify(LeadText::to($this->lead, $text));

        return count($this->texts->sent) > $before;
    };
    $this->counted = fn (): array => GymSmsCounts::of([$this->gym->id => GymSmsAllowance::monthOf($this->gym)])[$this->gym->id];
});

it('sends up to the limit, holds the rest for good, and starts again on the 1st', function () {
    ($this->isBilled)();

    expect([($this->text)(), ($this->text)(), ($this->text)(), ($this->text)()])->toBe([true, true, true, false])
        ->and(($this->counted)())->toBe(['sent' => 3, 'held' => 1]);

    $this->travelTo(CarbonImmutable::parse('2027-01-01 08:00', 'Africa/Addis_Ababa'));
    expect(($this->text)())->toBeTrue()
        ->and($this->texts->sent)->toHaveCount(4);
});

it('holds a long text that doesn\'t fit, and still sends a short one', function () {
    ($this->isBilled)();
    ($this->text)();
    ($this->text)();

    expect(($this->text)(str_repeat('a', 200)))->toBeFalse()
        ->and(($this->text)())->toBeTrue()
        ->and(($this->counted)())->toBe(['sent' => 3, 'held' => 2]);
});

it('always sends what must go, counts it, and never holds a sign-in code', function () {
    ($this->isBilled)();
    $member = Member::factory()->for($this->branch, 'homeBranch')->create();
    foreach (range(1, 3) as $time) {
        ($this->text)();
    }

    $member->notifyNow(MemberErasureScheduled::for($member, $this->gym));
    User::factory()->withPhone('0911 22 33 44')->create()->notifyNow(new SignInCodeNotification('123456'));

    expect($this->texts->sent)->toHaveCount(5)
        ->and(($this->counted)()['sent'])->toBeGreaterThan(3)
        ->and(($this->text)())->toBeFalse();
});

it('limits nothing for a gym that isn\'t billed, or whose plan has no limit', function () {
    foreach (range(1, 5) as $time) {
        expect(($this->text)())->toBeTrue();
    }

    $this->plan->setToInclude(Feature::cases())->save();
    ($this->isBilled)();
    expect(($this->text)())->toBeTrue();
});

it('counts on a free trial, which has everything else without limits', function () {
    $this->plan->setToInclude([], [Limit::Sms->value => 1, Limit::Members->value => 1])->save();
    ($this->isBilled)(30);
    $package = app(Packages::class)->of($this->gym);

    expect($package->features)->toBe(Feature::cases())
        ->and($package->limitOf(Limit::Members))->toBeNull()
        ->and([($this->text)(), ($this->text)()])->toBe([true, false]);
});

it('allows more with an extra', function () {
    ($this->isBilled)();
    GymExtra::give($this->gym, ExtraTerms::more(Limit::Sms, 2, monthlyPrice: Money::of('100')), 'A busy month.', null);

    expect(array_map(fn (): bool => ($this->text)(), range(1, 6)))->toBe([true, true, true, true, true, false]);
});

it('still sends when the count can\'t be read', function () {
    ($this->isBilled)();
    $this->mock(IncludedInPlan::class)->shouldReceive('packageOf')->andThrow(new RuntimeException('No.'));
    app()->forgetScopedInstances();

    expect(($this->text)())->toBeTrue();
});

it('starts a lower limit on the 1st when gyms are on the plan, and a higher one at once', function () {
    ($this->isBilled)();
    $admin = User::factory()->create();
    $change = fn (?int $most) => $this->plan->change([], Feature::cases(), [Limit::Sms->value => $most], $admin);

    $change(2);
    expect($this->plan->limitOf(Limit::Sms))->toBe(3)
        ->and($this->plan->nextSmsLimit()['most'])->toBe(2)
        ->and($this->plan->nextSmsLimit()['from']->toDateString())->toBe('2027-01-01')
        ->and(PlatformLogText::of(PlatformActivity::query()->latest('id')->firstOrFail()))->toContain('most SMS a month: 2 (was 3)');

    $change(10);
    expect($this->plan->limitOf(Limit::Sms))->toBe(10)->and($this->plan->nextSmsLimit())->toBeNull();

    $change(5);
    $this->travelTo(CarbonImmutable::parse('2027-01-01 00:01', 'Africa/Addis_Ababa'));
    expect($this->plan->refresh()->limitOf(Limit::Sms))->toBe(5)->and($this->plan->nextSmsLimit())->toBeNull();

    $change(null);
    expect($this->plan->limitOf(Limit::Sms))->toBeNull();
    $change(4);
    expect($this->plan->limitOf(Limit::Sms))->toBeNull()->and($this->plan->nextSmsLimit()['from']->toDateString())->toBe('2027-02-01');
});

it('sets a limit at once on a plan no gym is on', function () {
    $this->plan->change([], Feature::cases(), [Limit::Sms->value => 1], User::factory()->create());

    expect($this->plan->limitOf(Limit::Sms))->toBe(1)->and($this->plan->nextSmsLimit())->toBeNull();
});

it('shows the lower number in the plan\'s form, and saving it again changes nothing', function () {
    ($this->isBilled)();
    actingAsPlatformAdminInPanel();
    $form = fn () => Livewire::test(EditPlatformPlan::class, ['record' => $this->plan->getRouteKey()]);

    $form()->fillForm(['most_sms' => 2])->call('save')->assertHasNoFormErrors();
    $lines = PlatformActivity::query()->count();
    $form()->assertSchemaStateSet(['most_sms' => 2])->assertSee('2 from 1 Jan 2027; until then 3.')->call('save');

    expect(PlatformActivity::query()->count())->toBe($lines)
        ->and($this->plan->refresh()->nextSmsLimit()['most'])->toBe(2);
});

it('tells whoever writes to a lead that the gym is out, and keeps nothing', function () {
    ($this->isBilled)();
    foreach (range(1, 3) as $time) {
        ($this->text)();
    }
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ViewLead::class, ['record' => $this->lead->getRouteKey()])
        ->callAction('text', ['text' => 'Hello Dawit'])
        ->assertNotified('The gym has too few SMS left this month for this text. Its platform plan allows 3 a month. An owner can ask for a bigger plan.');

    expect(DB::table('lead_notes')->where('body', 'Hello Dawit')->count())->toBe(0)
        ->and(($this->counted)())->toBe(['sent' => 3, 'held' => 0]);
});
