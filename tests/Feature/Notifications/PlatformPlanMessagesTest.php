<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Notifications\Push\PushChannel;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlanRequest;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Notifications\GymBillNotification;
use App\Notifications\GymTrialEndsSoon;
use App\Notifications\MessageText;
use App\Notifications\PlatformPlanChanged;
use App\Notifications\PlatformPlanDeclined;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $this->starter = PlatformPlan::factory()->including([Feature::Classes, Feature::Shop], [Limit::Members->value => 1])->create(['name' => 'Starter']);
    $this->premium = PlatformPlan::factory()->including([Feature::Classes, Feature::Training, Feature::Offers])->create(['name' => 'Premium']);
    $this->text = fn (GymBillNotification $message, string $part, string $language = 'en'): string => MessageText::forStaff($message->databaseType($this->owner), $part, [...$message->toArray($this->owner)['details'], 'gym' => 'Demo Gym'], $language);
});

it('tells only the owners what a new plan opened, and what ends and when', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->starter), firstBillingDay: CarbonImmutable::parse('2026-12-10'));
    $this->artisan('platform-billing:run');

    GymSubscription::of($this->gym)?->change(new SubscriptionTerms($this->premium));

    Notification::assertSentTo($this->owner, PlatformPlanChanged::class, function (PlatformPlanChanged $message, array $channels): bool {
        expect($channels)->toBe(['database', PushChannel::class, SmsChannel::class])
            ->and(($this->text)($message, 'sms'))->toBe('Demo Gym: your platform plan is now Premium. New now: Personal training, Offers and discounts. Until 9 January 2027 only: Desk shop.')
            ->and(($this->text)($message, 'body'))->toContain('The price applies from your next invoice.')
            ->and(($this->text)($message, 'sms', 'am'))->toContain('Premium', 'የግል ስልጠና', 'የመስተንግዶ ሱቅ')->not->toContain('Desk shop')->not->toContain(':features');

        return true;
    });
    Notification::assertNotSentTo($this->manager, PlatformPlanChanged::class);
});

it('says nothing when only the price or the months change, and says when the features are the same', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->starter));
    GymSubscription::of($this->gym)?->change(new SubscriptionTerms($this->starter, monthsPerInvoice: 3));
    Notification::assertNothingSent();

    $same = PlatformPlan::factory()->including([Feature::Classes, Feature::Shop])->create(['name' => 'Starter Plus']);
    GymSubscription::of($this->gym)?->change(new SubscriptionTerms($same));

    Notification::assertSentTo($this->owner, PlatformPlanChanged::class, fn (PlatformPlanChanged $message): bool => ($this->text)($message, 'sms') === 'Demo Gym: your platform plan is now Starter Plus, with the same features. The price applies from your next invoice.');
});

it('tells the owners why a request was declined, and that an accepted one changed the plan', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->starter));
    $admin = User::factory()->create();
    PlanRequest::ask($this->owner, $this->premium)->decline($admin, 'Please pay the open invoice first.');

    Notification::assertSentTo($this->owner, PlatformPlanDeclined::class, fn (PlatformPlanDeclined $message): bool => ($this->text)($message, 'sms') === 'Demo Gym: your request for the Premium plan wasn\'t accepted. Why: Please pay the open invoice first.');
    Notification::assertNotSentTo($this->owner, PlatformPlanChanged::class);

    PlanRequest::ask($this->owner, $this->premium)->accept(new SubscriptionTerms($this->premium), $admin);

    Notification::assertSentToTimes($this->owner, PlatformPlanChanged::class, 1);
});

it('tells owners three days before the trial ends what the plan lacks, once', function () {
    $branch = Branch::factory()->for($this->gym)->create();
    foreach ([1, 2] as $ignored) {
        Membership::factory()->for(Member::factory()->for($branch, 'homeBranch'))->create(['starts_on' => '2026-12-01', 'ends_on' => '2027-02-28']);
    }
    // The last day of the trial is 19 December.
    GymSubscription::start($this->gym, new SubscriptionTerms($this->starter), trialDays: 10);
    $runOn = function (string $day): void {
        $this->travelTo(CarbonImmutable::parse($day.' 10:00', 'Africa/Addis_Ababa'));
        $this->artisan('platform-billing:run')->assertSuccessful();
    };

    $runOn('2026-12-15');
    Notification::assertNotSentTo($this->owner, GymTrialEndsSoon::class);

    $runOn('2026-12-16');
    $runOn('2026-12-17');
    Notification::assertSentToTimes($this->owner, GymTrialEndsSoon::class, 1);
    Notification::assertSentTo($this->owner, GymTrialEndsSoon::class, fn (GymTrialEndsSoon $message): bool => str_starts_with(
        ($this->text)($message, 'sms'),
        'Demo Gym: the free trial ends on 19 December 2026, then you are on Starter. After that you no longer have: Personal training, Member progress,',
    ) && str_contains(($this->text)($message, 'sms'), 'Members with a running membership: it allows 1, you have 2.'));
});

it('says nothing before a trial ends when the plan has everything', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms(PlatformPlan::factory()->create()), trialDays: 3);

    $this->artisan('platform-billing:run');

    Notification::assertNotSentTo($this->owner, GymTrialEndsSoon::class);
});

it('is said again before a longer trial ends', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->starter), trialDays: 10);
    GymSubscription::of($this->gym)?->forceFill(['trial_reminder_sent_at' => now()])->save();

    GymSubscription::of($this->gym)?->extendTrial($this->gym, CarbonImmutable::parse('2026-12-31'));

    expect(GymSubscription::of($this->gym)?->trial_reminder_sent_at)->toBeNull();
});
