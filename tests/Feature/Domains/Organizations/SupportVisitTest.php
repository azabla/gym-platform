<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Notifications\Push\PushChannel;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Exceptions\SupportVisitRefused;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Models\SupportVisit;
use App\Notifications\SupportVisitStarted;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-28 23:30', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $this->admin = User::factory()->create(['name' => 'Selam Tadesse']);
    $this->admin->makePlatformAdmin();
});

it('opens the gym to an admin for an hour and tells its owners at once, by every way, even at night and while paused', function () {
    $this->gym->suspend($this->admin, 'Unpaid.');

    $visit = SupportVisit::start($this->admin, $this->gym, '  Owner called: the plans page looks wrong.  ');

    expect($visit->reason)->toBe('Owner called: the plans page looks wrong.')
        ->and($visit->ends_at->equalTo(CarbonImmutable::now()->addHour()))->toBeTrue()
        ->and($visit->isOpen())->toBeTrue();

    Notification::assertSentTo($this->owner, SupportVisitStarted::class, function (SupportVisitStarted $message): bool {
        return $message->via($this->owner) === ['database', PushChannel::class, SmsChannel::class]
            && $message->shouldSend($this->owner, SmsChannel::class)
            && $message->toArray($this->owner)['details'] === ['admin' => 'Selam Tadesse', 'reason' => 'Owner called: the plans page looks wrong.', 'until' => '00:30'];
    });
    Notification::assertNotSentTo($this->manager, SupportVisitStarted::class);
});

it('carries on an admin\'s open visit instead of starting another, and ends it', function () {
    $visit = SupportVisit::start($this->admin, $this->gym, 'First call.');

    expect(SupportVisit::start($this->admin, $this->gym, 'Again.')->is($visit))->toBeTrue();
    Notification::assertSentToTimes($this->owner, SupportVisitStarted::class, 1);

    $visit->end();

    expect($visit->refresh()->isOpen())->toBeFalse()
        ->and(SupportVisit::openFor($this->admin, $this->gym))->toBeNull();

    $this->travel(2)->hours();
    $later = SupportVisit::start($this->admin, $this->gym, 'Second call.');
    $this->travel(61)->minutes();

    expect($later->isOpen())->toBeFalse();
});

it('refuses someone who isn\'t an admin, and a visit without a reason', function () {
    expect(fn () => SupportVisit::start($this->owner->user, $this->gym, 'Curious.'))->toThrow(SupportVisitRefused::class, 'Only platform admins')
        ->and(fn () => SupportVisit::start($this->admin, $this->gym, '  '))->toThrow(SupportVisitRefused::class, 'Say why');

    expect(SupportVisit::query()->acrossOrganizations()->count())->toBe(0);
});
