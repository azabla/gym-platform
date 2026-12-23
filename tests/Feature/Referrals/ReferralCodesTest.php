<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use App\Domains\Shared\Money\Money;
use App\Notifications\PromoCodeGiven;
use App\Notifications\ReferralRewarded;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->today = $this->gym->today();
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->friend = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->monthly = Plan::factory()->for($this->gym)->create(['price' => Money::of('2,500'), 'duration_count' => 1, 'duration_unit' => 'month']);
    $this->pay = fn (Membership $membership, string $amount): Payment => Payment::receive($membership, Money::of($amount), PaymentMethod::Cash, null, $this->main, $this->today, $this->owner);
    $this->rewards = fn (): array => PromoCode::query()->where('member_id', $this->hana->id)->get()->all();
});

it('gives the friend a welcome code when they are recorded, and the member theirs once the first plan is paid in full', function () {
    ReferralTerms::of($this->gym)->set('300', '10%');
    Referrals::recordFor($this->friend, $this->hana);

    $welcome = PromoCode::query()->where('member_id', $this->friend->id)->sole();
    expect($welcome->discount)->toBe('10%')
        ->and($welcome->ends_on->toDateString())->toBe('2027-01-23')
        ->and($welcome->covers_plans)->toBeTrue()
        ->and($welcome->training_cover)->toBe(Coverage::None)
        ->and($welcome->class_passes_cover)->toBe(Coverage::None);
    Notification::assertSentTo($this->friend, PromoCodeGiven::class);

    $membership = Membership::sell($this->friend, $this->monthly, $this->today, $this->owner);
    ($this->pay)($membership, '1,000');
    expect(($this->rewards)())->toBe([]);

    ($this->pay)($membership, '1,500');
    [$reward] = ($this->rewards)();
    expect($reward->discount)->toBe('300')
        ->and($reward->ends_on->toDateString())->toBe('2027-03-24')
        ->and($reward->training_cover)->toBe(Coverage::All)
        ->and($reward->created_by_staff_id)->toBeNull()
        ->and($reward->offer)->toBe($welcome->offer);

    Notification::assertSentTo($this->hana, ReferralRewarded::class, fn (ReferralRewarded $message): bool => ! str_contains(json_encode($message->toArray($this->hana)), $this->friend->full_name)
        && $message->toSms($this->hana) === "Demo Gym: a friend you invited joined. Thank you! Your code {$reward->code} takes 300.00 ETB off. Use it by 24 March 2027.");
    Notification::assertNotSentTo($this->hana, PromoCodeGiven::class);

    // The next plan, or paying again after a void, gives nothing more.
    $payment = Payment::query()->orderByDesc('id')->firstOrFail();
    $payment->void($this->owner, 'Typed twice');
    ($this->pay)($membership, '1,500');
    ($this->pay)(Membership::sell($this->friend, $this->monthly, $membership->ends_on->addDay(), $this->owner), '2,500');
    expect(($this->rewards)())->toHaveCount(1);
});

it('gives no reward for a trial, a day pass, a second plan, a friend nobody sent or a member archived since', function () {
    ReferralTerms::of($this->gym)->set('300', null);
    Referrals::recordFor($this->friend, $this->hana);
    expect(PromoCode::query()->exists())->toBeFalse();

    $dayPass = Plan::factory()->for($this->gym)->create(['price' => Money::of('100'), 'sold_to_walk_ins' => true, 'duration_count' => 1, 'duration_unit' => 'day']);
    ($this->pay)(Membership::sell($this->friend, $dayPass, $this->today, $this->owner), '100');

    // The first real plan is never paid; paying the second doesn't count.
    $first = Membership::sell($this->friend, $this->monthly, $this->today->addDay(), $this->owner);
    ($this->pay)(Membership::sell($this->friend, $this->monthly, $first->ends_on->addDay(), $this->owner), '2,500');

    $nobodys = Member::factory()->for($this->main, 'homeBranch')->create();
    ($this->pay)(Membership::sell($nobodys, $this->monthly, $this->today, $this->owner), '2,500');
    expect(PromoCode::query()->exists())->toBeFalse();

    $this->hana->delete();
    ($this->pay)($first, '2,500');
    expect(PromoCode::query()->exists())->toBeFalse();
});

it('is off until the owner sets it, checks what is typed, and logs each change', function () {
    expect(ReferralTerms::of($this->gym)->areOn())->toBeFalse();
    Referrals::recordFor($this->friend, $this->hana);
    ($this->pay)(Membership::sell($this->friend, $this->monthly, $this->today, $this->owner), '2,500');
    expect(PromoCode::query()->exists())->toBeFalse();

    expect(fn () => ReferralTerms::of($this->gym)->set('lots', null))->toThrow(InvalidDiscount::class);

    ReferralTerms::of($this->gym)->set(' 10% ', '');
    ReferralTerms::of($this->gym)->set('10%', null);
    ReferralTerms::of($this->gym)->set('10%', '200');
    $lines = ActivityRecord::query()->where('action', ActivityAction::ReferralTermsSet)->orderBy('id')->get();

    expect(ReferralTerms::query()->count())->toBe(1)
        ->and($lines->map(fn (ActivityRecord $record): string => MoneyLogText::of($record))->all())->toBe([
            'Refer a friend: the member gets 10%, the friend nothing',
            'Refer a friend: the member gets 10%, the friend 200',
        ]);
});
