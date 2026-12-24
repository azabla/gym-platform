<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Notifications\AgreedPartReminder;
use App\Notifications\PartsAgreedWithYou;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $plan = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('1000')]);
    $this->membership = Membership::factory()->create(['member_id' => $this->member->id, 'plan_id' => $plan->id]);
    $this->agree = fn (array $parts, Membership|ClassPass|null $sale = null): PaymentAgreement => PaymentAgreement::agree(
        $sale ?? $this->membership,
        array_map(fn (string $day, string $amount): array => ['due_on' => CarbonImmutable::parse($day), 'amount' => Money::of($amount)], array_keys($parts), array_values($parts)),
        $this->owner,
    );
    $this->pay = fn (string $amount): Payment => Payment::receive($this->membership, Money::of($amount), PaymentMethod::Cash, null, $this->main, $this->gym->today(), $this->owner);
    $this->remindAt = function (string $at): void {
        $this->travelTo(CarbonImmutable::parse($at, 'Africa/Addis_Ababa'));
        $this->artisan('notifications:send-pack-reminders')->assertSuccessful();
        actingAsOrganization($this->gym);
    };
    $this->texts = fn (Member $member): array => collect(Notification::sent($member, AgreedPartReminder::class))
        ->map(fn (AgreedPartReminder $reminder): string => $reminder->databaseType($member).': '.$reminder->toSms($member))->all();
});

it('tells the member what was agreed, by SMS too without the app', function () {
    Notification::fake();
    ($this->agree)(['2026-12-10' => '400', '2026-12-20' => '600']);
    ($this->pay)('400');
    ($this->agree)(['2026-12-24' => '600']);

    $sent = Notification::sent($this->member, PartsAgreedWithYou::class);

    expect($sent->map(fn (PartsAgreedWithYou $message): string => $message->toSms($this->member))->all())->toBe([
        'Demo Gym: you agreed to pay 1,000.00 ETB for Monthly in 2 parts. The first, 400.00 ETB, is due on 10 December 2026.',
        'Demo Gym: you agreed to pay the 600.00 ETB owed for Monthly by 24 December 2026.',
    ])
        ->and($sent[0]->via($this->member))->toContain(SmsChannel::class)
        ->and($sent[0]->toArray($this->member)['data'])->toMatchArray(['membership_id' => (string) $this->membership->id]);
});

it('reminds 3 days before each part, on the day and 3 days after, once each, of what is still owed on it', function () {
    ($this->agree)(['2026-12-13' => '400', '2026-12-20' => '600']);
    Notification::fake();

    // Not on the day it was agreed, though the first part is 3 days away.
    ($this->remindAt)('2026-12-10 15:00');
    expect(($this->texts)($this->member))->toBe([]);

    ($this->pay)('500');
    ($this->remindAt)('2026-12-13 09:00');
    ($this->remindAt)('2026-12-17 08:00');
    expect(($this->texts)($this->member))->toBe([]);

    ($this->remindAt)('2026-12-17 09:00');
    ($this->remindAt)('2026-12-17 12:00');
    ($this->remindAt)('2026-12-18 09:00');
    ($this->remindAt)('2026-12-20 09:00');
    ($this->remindAt)('2026-12-23 09:00');

    expect(($this->texts)($this->member))->toBe([
        'part_due_soon: Demo Gym: your next part for Monthly, 500.00 ETB, is due on 20 December 2026. Pay at the desk or in the app.',
        'part_due_today: Demo Gym: your part for Monthly, 500.00 ETB, is due today. Pay at the desk or in the app.',
        'part_late: Demo Gym: your part for Monthly was due on 20 December 2026. Still owed on it: 500.00 ETB. Pay at the desk or in the app.',
    ]);
});

it('doesn\'t remind about a cancelled sale, an agreement ended or replaced, an archived member\'s or at a paused gym', function () {
    $pass = fn (Member $member): ClassPass => ClassPass::factory()->create(['member_id' => $member->id, 'price' => Money::of('1000')]);
    $archived = Member::factory()->for($this->main, 'homeBranch')->create();

    $cancelled = $pass($this->member);
    ($this->agree)(['2026-12-15' => '400', '2026-12-20' => '600'], $cancelled);
    $cancelled->cancel($this->owner, 'Moved away');
    ($this->agree)(['2026-12-15' => '400', '2026-12-20' => '600'], $pass($this->member))->end($this->owner, 'Paying later');
    ($this->agree)(['2026-12-15' => '400', '2026-12-20' => '600']);
    ($this->agree)(['2026-12-16' => '400', '2026-12-26' => '600']);
    ($this->agree)(['2026-12-15' => '400', '2026-12-20' => '600'], $pass($archived));
    $archived->delete();
    Notification::fake();

    ($this->remindAt)('2026-12-12 09:00');
    expect(($this->texts)($this->member))->toBe([])
        ->and(Notification::sent($archived, AgreedPartReminder::class))->toHaveCount(0);

    $this->gym->forceFill(['suspended_at' => CarbonImmutable::now()])->save();
    ($this->remindAt)('2026-12-13 09:00');
    expect(($this->texts)($this->member))->toBe([]);

    $this->gym->forceFill(['suspended_at' => null])->save();
    ($this->remindAt)('2026-12-13 10:00');
    expect(($this->texts)($this->member))->toHaveCount(1);
});
