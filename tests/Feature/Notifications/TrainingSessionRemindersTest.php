<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Notifications\MessageText;
use App\Notifications\TrainingSessionSoon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 05:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->member = Member::factory()->for(Branch::factory()->for($this->gym), 'homeBranch')->create();
    $this->pack = TrainingPack::factory()->for($this->member)->create();
    $this->at = fn (string $local, TrainingSessionStatus $status = TrainingSessionStatus::Booked): TrainingSession => TrainingSession::factory()->for($this->pack, 'pack')->status($status)
        ->create(['starts_at' => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc()]);
});

it('reminds the member of a booked session starting within two hours, once', function () {
    $soon = ($this->at)('2026-12-01 07:00');
    ($this->at)('2026-12-01 07:30');
    ($this->at)('2026-12-01 06:00', TrainingSessionStatus::Requested);
    ($this->at)('2026-12-01 06:30', TrainingSessionStatus::Cancelled);

    $this->artisan('training:remind-sessions')->assertSuccessful();
    $this->artisan('training:remind-sessions')->assertSuccessful();

    Notification::assertSentToTimes($this->member, TrainingSessionSoon::class, 1);
    expect($soon->refresh()->reminded_at)->not->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2026-12-01 05:45', 'Africa/Addis_Ababa'));
    $this->artisan('training:remind-sessions')->assertSuccessful();

    Notification::assertSentToTimes($this->member, TrainingSessionSoon::class, 2);
});

it('says when and with whom, in the gym\'s time, in English and Amharic', function () {
    $session = ($this->at)('2026-12-01 07:00');
    $details = app(CurrentOrganization::class)->run($this->gym, fn (): array => TrainingSessionSoon::for($session)->toArray($this->member)['details']);

    expect(MessageText::body('training_session_reminder', $details, 'en'))->toBe("Your session with {$details['trainer']} at Demo Gym starts at 07:00 today.")
        ->and(MessageText::title('training_session_reminder', $details, 'am'))->toBe('ክፍለ ጊዜ በ07:00');
});

it('reminds nobody at a paused gym', function () {
    ($this->at)('2026-12-01 07:00');
    $this->gym->suspend(User::factory()->create(), 'Hasn\'t paid.');

    $this->artisan('training:remind-sessions')->assertSuccessful();

    Notification::assertNothingSent();
});
