<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Training\Enums\TrainingPackStatus;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->now = CarbonImmutable::now();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->branch, 'homeBranch')->create();
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->desk = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->pack = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create([
        'sessions_count' => 2, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31',
    ]);
    $this->at = fn (string $local): CarbonImmutable => CarbonImmutable::parse($local, 'Africa/Addis_Ababa');
});

it('books sessions in the gym\'s time, holding one each, until none are left to book', function () {
    $session = $this->pack->book(($this->at)('2026-12-02 07:00'), 60, $this->desk, $this->now, 'Legs');

    expect($session->starts_at->toIso8601String())->toBe('2026-12-02T04:00:00+00:00')
        ->and($session->status)->toBe(TrainingSessionStatus::Booked)
        ->and($session->member_id)->toBe($this->member->id)
        ->and($session->trainer_staff_id)->toBe($this->trainer->id)
        ->and($this->pack->sessionsHeld())->toBe(1)
        ->and($this->pack->sessionsLeftToBook())->toBe(1);

    $this->pack->book(($this->at)('2026-12-03 07:00'), 60, $this->desk, $this->now);

    expect(fn () => $this->pack->book(($this->at)('2026-12-04 07:00'), 60, $this->desk, $this->now))
        ->toThrow(TrainingRefused::class, 'Every session of this training is used or already booked.');
});

it('refuses a day outside the training, a length not offered, a time the trainer is busy, and a past time asked for in the app', function () {
    $other = TrainingPack::factory()->for(Member::factory()->for($this->branch, 'homeBranch'))->trainedBy($this->trainer)->create();
    $other->book(($this->at)('2026-12-02 07:00'), 60, $this->desk, $this->now);

    $refusal = fn (string $local, int $minutes = 60, bool $byTheMember = false): ?string => $this->pack->refusalToBook(($this->at)($local), $minutes, $byTheMember, $this->now)?->field;

    expect($refusal('2027-01-01 07:00'))->toBe('starts_at')
        ->and($refusal('2026-12-05 07:00', 50))->toBe('minutes')
        ->and($refusal('2026-12-02 07:30'))->toBe('starts_at')
        ->and($refusal('2026-12-02 08:00'))->toBeNull()
        ->and($refusal('2026-12-02 06:00'))->toBeNull()
        ->and($refusal('2026-12-01 08:00', 60, true))->toBe('starts_at')
        ->and($refusal('2026-12-01 08:00'))->toBeNull();
});

it('marks a booked session done or no-show once it has started, both using up a session, until the training is used up', function () {
    $first = $this->pack->book(($this->at)('2026-12-02 07:00'), 60, $this->desk, $this->now);
    $second = $this->pack->book(($this->at)('2026-12-03 07:00'), 60, $this->desk, $this->now);

    expect(fn () => $first->markDone($this->trainer, $this->now))->toThrow(TrainingRefused::class, 'A session can be marked once it has started.');

    $first->markDone($this->trainer, ($this->at)('2026-12-02 07:05'));
    $second->markNoShow($this->desk, ($this->at)('2026-12-03 08:00'));

    expect($first->refresh()->status)->toBe(TrainingSessionStatus::Done)
        ->and($first->marked_by_staff_id)->toBe($this->trainer->id)
        ->and($second->refresh()->status)->toBe(TrainingSessionStatus::NoShow)
        ->and($this->pack->refresh()->sessionsUsed())->toBe(2)
        ->and($this->pack->statusOn(CarbonImmutable::parse('2026-12-04')))->toBe(TrainingPackStatus::UsedUp);

    expect(fn () => $first->markNoShow($this->desk, ($this->at)('2026-12-04 08:00')))->toThrow(TrainingRefused::class, 'This session isn\'t booked.');
});

it('gives a cancelled session back; the member cancels only up to 12 hours before, staff any time', function () {
    $session = $this->pack->book(($this->at)('2026-12-02 07:00'), 60, $this->desk, $this->now);

    expect($session->refusalToCancel(true, ($this->at)('2026-12-01 19:30')))->toBeInstanceOf(TrainingRefused::class)
        ->and($session->refusalToCancel(true, ($this->at)('2026-12-01 18:59')))->toBeNull();

    $session->cancel($this->desk, ($this->at)('2026-12-02 06:30'));

    expect($session->refresh()->status)->toBe(TrainingSessionStatus::Cancelled)
        ->and($session->cancelled_by_staff_id)->toBe($this->desk->id)
        ->and($this->pack->sessionsLeftToBook())->toBe(2);

    expect(fn () => $session->cancel($this->desk, $this->now))->toThrow(TrainingRefused::class);
});

it('takes no bookings on cancelled or ended training', function () {
    $this->pack->cancel($this->desk, 'Moved');

    expect($this->pack->refusalToBook(($this->at)('2026-12-02 07:00'), 60, false, $this->now)?->field)->toBe('training_pack');

    $ended = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['starts_on' => '2026-10-01', 'ends_on' => '2026-11-30']);

    expect($ended->refusalToBook(($this->at)('2026-11-30 07:00'), 60, false, $this->now)?->field)->toBe('training_pack');
});
