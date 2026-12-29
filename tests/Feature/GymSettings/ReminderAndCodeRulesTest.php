<?php

declare(strict_types=1);

use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Notifications\ClassPassReminder;
use App\Notifications\InvoiceReminder;
use App\Notifications\MembershipExpired;
use App\Notifications\MembershipExpiring;
use App\Notifications\TrainingPackReminder;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->set = fn (array $rules) => GymRules::of($this->gym)->set($rules, $this->owner);
    $this->remindAt = function (string $local): void {
        $this->travelTo(CarbonImmutable::parse($local, 'Africa/Addis_Ababa'));
        $this->artisan('notifications:send-membership-reminders')->assertSuccessful();
        $this->artisan('notifications:send-pack-reminders')->assertSuccessful();
        actingAsOrganization($this->gym);
    };
    $this->endingOn = fn (string $day): Membership => Membership::factory()->for($this->member)->for(Plan::factory()->for($this->gym))
        ->create(['starts_on' => '2026-11-15', 'ends_on' => $day]);
});

it('reminds of a membership on the days the gym chose, with the SMS on the one it chose, from its hour', function () {
    ($this->endingOn)('2026-12-11');
    ($this->set)(['membership_reminder_days' => [2, 10], 'membership_sms_day' => 10, 'reminders_from_hour' => 18]);

    ($this->remindAt)('2026-12-01 17:59');
    Notification::assertNothingSent();

    ($this->remindAt)('2026-12-01 18:00');
    Notification::assertSentTo($this->member, MembershipExpiring::class, fn (MembershipExpiring $reminder): bool => in_array(SmsChannel::class, $reminder->via($this->member), true));

    // The days every gym starts with no longer count.
    ($this->remindAt)('2026-12-06 19:00');
    ($this->remindAt)('2026-12-08 19:00');
    Notification::assertSentToTimes($this->member, MembershipExpiring::class, 1);

    ($this->remindAt)('2026-12-09 19:00');
    Notification::assertSentToTimes($this->member, MembershipExpiring::class, 2);
});

it('sends nothing about memberships the gym turned off', function () {
    ($this->endingOn)('2026-12-04');
    ($this->set)(['membership_reminder_days' => [], 'membership_ended_message' => false]);

    ($this->remindAt)('2026-12-01 09:00');
    ($this->remindAt)('2026-12-03 09:00');
    ($this->remindAt)('2026-12-05 09:00');

    Notification::assertNothingSent();
    expect(GymRules::of($this->gym)->membership_sms_day)->toBeNull();
});

it('says a membership ended unless the gym turned that off', function () {
    ($this->endingOn)('2026-12-04');
    ($this->set)(['membership_reminder_days' => []]);

    ($this->remindAt)('2026-12-05 09:00');

    Notification::assertSentToTimes($this->member, MembershipExpired::class, 1);
});

it('reminds of training and class passes on the days the gym chose, by SMS when it chose one', function () {
    TrainingPack::factory()->for($this->member)->create(['starts_on' => '2026-11-15', 'ends_on' => '2026-12-08']);
    ClassPass::factory()->for($this->member)->ofType(ClassPassType::factory()->for($this->gym)->create(['name' => '10 classes']))->create(['starts_on' => '2026-11-15', 'ends_on' => '2026-12-08']);
    ($this->set)(['pack_reminder_days' => [7], 'pack_sms_day' => 7]);

    ($this->remindAt)('2026-12-01 09:00');
    ($this->remindAt)('2026-12-05 09:00');

    Notification::assertSentToTimes($this->member, TrainingPackReminder::class, 1);
    Notification::assertSentToTimes($this->member, ClassPassReminder::class, 1);
    Notification::assertSentTo($this->member, ClassPassReminder::class, fn (ClassPassReminder $reminder): bool => in_array(SmsChannel::class, $reminder->via($this->member), true)
        && str_starts_with($reminder->toSms($this->member), 'Demo Gym: your 10 classes class pass ends on 8 December 2026.'));
});

it('reminds of an invoice on the days before and after the gym chose', function () {
    Invoice::raise($this->owner, $this->member, $this->main, [['description' => 'Locker', 'quantity' => 1, 'unit_price' => Money::of('300')]], CarbonImmutable::parse('2026-12-08'));
    ($this->set)(['due_reminder_days' => [7, -10]]);
    $kinds = fn (): array => collect(Notification::sent($this->member, InvoiceReminder::class))->map(fn (InvoiceReminder $reminder): string => $reminder->databaseType($this->member))->all();

    foreach (['2026-12-01', '2026-12-05', '2026-12-08', '2026-12-11', '2026-12-18'] as $day) {
        ($this->remindAt)("{$day} 09:00");
    }

    expect($kinds())->toBe(['invoice_due_soon', 'invoice_overdue']);
});

it('gives codes that last as long as the gym chose', function () {
    ReferralTerms::of($this->gym)->set('300', '10%');
    $before = PromoCode::giveTo($this->member, '10%', $this->owner, $this->gym->today());
    ($this->set)(['promo_code_days' => 7, 'welcome_code_days' => 14]);

    $friend = Member::factory()->for($this->main, 'homeBranch')->create();
    Referrals::recordFor($friend, $this->member);

    expect(PromoCode::giveTo($this->member, '10%', $this->owner, $this->gym->today())->ends_on->toDateString())->toBe('2026-12-08')
        ->and(PromoCode::query()->where('member_id', $friend->id)->sole()->ends_on->toDateString())->toBe('2026-12-15')
        ->and($before->refresh()->ends_on->toDateString())->toBe('2026-12-31');
});

it('keeps days once each, the first sent first, and logs them in words', function () {
    ($this->set)(['membership_reminder_days' => [1, 7, 7], 'membership_sms_day' => null, 'due_reminder_days' => [-3, 0]]);

    expect(GymRules::query()->sole()->membership_reminder_days)->toBe([7, 1])
        ->and(MoneyLogText::of(ActivityRecord::query()->sole()))->toBe(implode(' · ', [
            'Reminders that a membership ends: 7 days before, 1 day before (was 5 days before, 3 days before, 1 day before)',
            'The membership reminder that also goes by SMS: No SMS (was 3 days before)',
            'Reminders of an invoice or a part to pay: On the day, 3 days after (was 3 days before, On the day, 3 days after)',
        ]));
});

it('says what can\'t be set', function (array $rules, string $on) {
    expect(array_keys(GymRules::of($this->gym)->problemsWith($rules)))->toBe([$on]);
})->with([
    'four days' => [['membership_reminder_days' => [1, 2, 3, 4]], 'membership_reminder_days'],
    'on the day, too late for a membership' => [['membership_reminder_days' => [0], 'membership_sms_day' => null], 'membership_reminder_days'],
    'an SMS on a day without a reminder' => [['membership_sms_day' => 4], 'membership_sms_day'],
    'days without the one of the SMS' => [['membership_reminder_days' => [7, 1]], 'membership_sms_day'],
    'too long after' => [['due_reminder_days' => [-31]], 'due_reminder_days'],
    'before 7' => [['reminders_from_hour' => 6], 'reminders_from_hour'],
    'a code for more than a year' => [['promo_code_days' => 366], 'promo_code_days'],
]);
