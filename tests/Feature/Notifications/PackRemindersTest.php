<?php

declare(strict_types=1);

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Notifications\Models\PushToken;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;

beforeEach(function () {
    // Tuesday 1 December 2026, 08:00 where the gym is.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00', 'Africa/Addis_Ababa'));
    $this->pushes = fakePushes();
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->desk = Staff::factory()->for($this->gym)->create();
    $this->tigist = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => '0922 34 56 78']);

    $tigistsPhone = User::factory()->withPhone('0922 34 56 78')->create()->createToken('Tigist\'s phone');
    PushToken::register($tigistsPhone->accessToken->tokenable_id, $tigistsPhone->accessToken->id, 'tigists-fcm-token', null);

    $this->package = TrainingPackage::factory()->for($this->gym)->create(['name' => 'Strength 4']);
    $this->pack = fn (array $attributes = []): TrainingPack => TrainingPack::factory()->for($this->tigist)
        ->create(['training_package_id' => $this->package->id, 'sessions_count' => 4, 'starts_on' => '2026-11-01', 'ends_on' => '2026-12-30', ...$attributes]);
    $this->sessions = fn (TrainingPack $pack, int $count, TrainingSessionStatus $status, ?CarbonImmutable $markedAt = null) => TrainingSession::factory()->count($count)
        ->create(['training_pack_id' => $pack->id, 'status' => $status, 'marked_at' => $markedAt]);

    $this->passType = ClassPassType::factory()->for($this->gym)->create(['name' => '5 classes', 'classes_count' => 2]);
    $this->pass = fn (array $attributes = []): ClassPass => ClassPass::factory()->for($this->tigist)->ofType($this->passType)
        ->create(['starts_on' => '2026-11-20', 'ends_on' => '2027-01-18', ...$attributes]);
    $this->boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->class = fn (string $local): GroupClass => GroupClass::factory()->for($this->boxing, 'classType')
        ->create(['branch_id' => $this->main->id, 'starts_at' => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc(), 'capacity' => 20]);
});

/**
 * Run the reminders at the given time where the gym is.
 */
function remindAboutPacksAt(string $localTime): void
{
    test()->travelTo(CarbonImmutable::parse($localTime, 'Africa/Addis_Ababa'));
    test()->artisan('notifications:send-pack-reminders')->assertSuccessful();
}

/**
 * The types of the messages Tigist got, oldest first.
 *
 * @return list<string>
 */
function tigistsMessages(): array
{
    return test()->tigist->notifications()->reorder('created_at')->pluck('type')->all();
}

it('tells the member when one session is left to book, once, from 09:00 where the gym is', function () {
    $pack = ($this->pack)();
    ($this->sessions)($pack, 2, TrainingSessionStatus::Done, CarbonImmutable::now()->subWeek());
    ($this->sessions)($pack, 1, TrainingSessionStatus::Booked);

    remindAboutPacksAt('2026-12-01 08:30');
    expect(tigistsMessages())->toBe([]);

    remindAboutPacksAt('2026-12-01 09:00');
    remindAboutPacksAt('2026-12-01 10:00');

    $message = $this->tigist->notifications()->sole();
    expect($message->type)->toBe('training_running_low')
        ->and($message->data['data'])->toBe(['training_pack_id' => (string) $pack->id, 'training_package_id' => (string) $this->package->id]);

    [, $push] = $this->pushes->sent[0];
    expect($push->title)->toBe('Training nearly used up')
        ->and($push->body)->toBe('Your Strength 4 training at Demo Gym is nearly used up. Buy more in the app to keep training.');
});

it('doesn\'t tell a member with sessions to spare, or one with another pack to book from', function () {
    $pack = ($this->pack)();
    ($this->sessions)($pack, 2, TrainingSessionStatus::Done, CarbonImmutable::now()->subWeek());

    remindAboutPacksAt('2026-12-01 09:00');
    expect(tigistsMessages())->toBe([]);

    ($this->sessions)($pack, 1, TrainingSessionStatus::Booked);
    ($this->pack)(['sessions_count' => 8]);

    remindAboutPacksAt('2026-12-01 10:00');
    expect(tigistsMessages())->toBe([]);
});

it('tells the member when the last session is used, but not about packs used up days ago', function () {
    $pack = ($this->pack)();
    ($this->sessions)($pack, 4, TrainingSessionStatus::Done, CarbonImmutable::now()->subHours(3));
    $old = ($this->pack)(['training_package_id' => TrainingPackage::factory()->for($this->gym)->create()->id]);
    ($this->sessions)($old, 4, TrainingSessionStatus::NoShow, CarbonImmutable::now()->subDays(5));

    remindAboutPacksAt('2026-12-01 09:00');

    expect(tigistsMessages())->toBe(['training_used_up']);
    [, $push] = $this->pushes->sent[0];
    expect($push->body)->toBe('You have used every session of your Strength 4 training at Demo Gym. Buy more in the app to keep training.');
});

it('reminds the member 3 and 1 days before the pack ends while sessions are left to book', function () {
    ($this->pack)(['ends_on' => '2026-12-04']);

    remindAboutPacksAt('2026-12-01 09:00');
    remindAboutPacksAt('2026-12-02 09:00');
    remindAboutPacksAt('2026-12-03 09:00');

    expect(tigistsMessages())->toBe(['training_ending', 'training_ending']);
    [, $push] = $this->pushes->sent[0];
    expect($push->title)->toBe('Training ending soon')
        ->and($push->body)->toBe('Your Strength 4 training at Demo Gym ends in 3 days, on 4 December 2026. Sessions left to book: 4.');
    [, $tomorrow] = $this->pushes->sent[1];
    expect($tomorrow->body)->toBe('Your Strength 4 training at Demo Gym ends tomorrow, 4 December 2026. Sessions left to book: 4.');
});

it('tells the member about a class pass with one class left, used up and ending', function () {
    $pass = ($this->pass)(['ends_on' => '2026-12-04']);
    $booking = ($this->class)('2026-12-01 18:00')->book($this->tigist, null, CarbonImmutable::now());

    remindAboutPacksAt('2026-12-01 09:00');

    expect(tigistsMessages())->toBe(['class_pass_running_low', 'class_pass_ending']);
    $message = $this->tigist->notifications()->where('type', 'class_pass_running_low')->sole();
    expect($message->data['data'])->toBe(['class_pass_id' => (string) $pass->id, 'class_pass_type_id' => (string) $this->passType->id]);
    [, $push] = $this->pushes->sent[0];
    expect($push->body)->toBe('Your 5 classes class pass at Demo Gym is nearly used up. Buy another in the app to keep coming to classes.');
    [, $ending] = $this->pushes->sent[1];
    expect($ending->body)->toBe('Your 5 classes class pass at Demo Gym ends in 3 days, on 4 December 2026. Classes left to book: 1.');

    $second = ($this->class)('2026-12-02 18:00')->book($this->tigist, null, CarbonImmutable::now());
    $this->travelTo(CarbonImmutable::parse('2026-12-02 19:00', 'Africa/Addis_Ababa'));
    $booking->mark(ClassBookingStatus::Attended, $this->desk, CarbonImmutable::now());
    $second->mark(ClassBookingStatus::NoShow, $this->desk, CarbonImmutable::now());

    remindAboutPacksAt('2026-12-02 20:00');

    expect(tigistsMessages())->toBe(['class_pass_running_low', 'class_pass_ending', 'class_pass_used_up']);
});

it('sends nothing for a paused gym, or a member who has left', function () {
    $pack = ($this->pack)();
    ($this->sessions)($pack, 3, TrainingSessionStatus::Done, CarbonImmutable::now()->subWeek());
    $this->gym->forceFill(['suspended_at' => CarbonImmutable::now()])->save();

    remindAboutPacksAt('2026-12-01 09:00');
    expect(tigistsMessages())->toBe([]);

    $this->gym->forceFill(['suspended_at' => null])->save();
    $this->tigist->delete();

    remindAboutPacksAt('2026-12-01 10:00');
    expect($this->tigist->notifications()->count())->toBe(0);
});

it('doesn\'t say a drop-in is running low when it is sold, only when it ends or is used', function () {
    ($this->pass)(['classes_count' => 1, 'ends_on' => '2026-12-04']);

    remindAboutPacksAt('2026-12-01 09:00');

    expect(tigistsMessages())->toBe(['class_pass_ending']);
});
