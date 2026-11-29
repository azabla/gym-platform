<?php

declare(strict_types=1);

use App\Domains\Attendance\Models\AccessCredential;
use App\Domains\Members\Exceptions\MemberErasureRefused;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Notifications\MemberErasureScheduled;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->member = Member::factory()->for(Branch::factory()->for($this->gym), 'homeBranch')->create();
});

it('archives the member, cancels what is running, stops their QR code and tells them by SMS the day', function () {
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('1,000')]);
    $past = Membership::sell($this->member, $plan, CarbonImmutable::parse('2026-09-01'), $this->owner);
    $running = Membership::sell($this->member, $plan, CarbonImmutable::parse('2026-11-20'), $this->owner);
    $credential = AccessCredential::factory()->for($this->member)->create();

    $this->member->requestErasure($this->owner, '  Asked at the desk.  ');

    $member = Member::query()->withTrashed()->findOrFail($this->member->id);
    expect($member->trashed())->toBeTrue()
        ->and($member->isBeingErased())->toBeTrue()
        ->and($member->erase_on->toDateString())->toBe('2026-12-29')
        ->and($member->erase_reason)->toBe('Asked at the desk.')
        ->and($running->refresh()->cancelled_at)->not->toBeNull()
        ->and($past->refresh()->cancelled_at)->toBeNull()
        ->and($credential->refresh()->revoked_at)->not->toBeNull();

    Notification::assertSentTo($member, MemberErasureScheduled::class, fn (MemberErasureScheduled $message): bool => in_array(SmsChannel::class, $message->via($member), true));

    expect(fn () => $member->requestErasure($this->owner, 'Again.'))->toThrow(MemberErasureRefused::class, 'already being erased');
});

it('brings the member back when an owner undoes it', function () {
    $this->member->requestErasure($this->owner, 'Asked by phone.');
    $member = Member::query()->withTrashed()->findOrFail($this->member->id);

    $member->undoErasure();

    expect($member->refresh()->trashed())->toBeFalse()
        ->and($member->isBeingErased())->toBeFalse()
        ->and($member->erase_on)->toBeNull();

    expect(fn () => $member->undoErasure())->toThrow(MemberErasureRefused::class, 'isn\'t being erased');
});

it('needs a reason', function () {
    expect(fn () => $this->member->requestErasure($this->owner, ' '))->toThrow(MemberErasureRefused::class, 'Say why');
});
