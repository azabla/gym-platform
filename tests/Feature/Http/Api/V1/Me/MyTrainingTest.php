<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Domains\Training\Models\TrainingSession;
use App\Notifications\MemberAskedForSession;
use App\Notifications\MemberCancelledSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Africa/Addis_Ababa'));
    Notification::fake();

    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->tigist = Member::factory()->for($this->branch, 'homeBranch')->create(['phone' => '0922 34 56 78']);
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->trainer->user->update(['name' => 'Abebe Kebede']);
    $package = TrainingPackage::factory()->for($this->gym)->create(['name' => '10 sessions']);
    $this->pack = TrainingPack::factory()->for($this->tigist)->trainedBy($this->trainer)->create([
        'training_package_id' => $package->id, 'price' => Money::of('6,000'), 'sessions_count' => 10,
        'starts_on' => '2026-12-01', 'ends_on' => '2027-01-29',
    ]);
});

function myTraining(string $route, array $parameters = []): string
{
    return route("api.v1.me.gyms.{$route}", ['organization' => 'demo-gym', ...$parameters]);
}

it('lists the member\'s training with its trainer, sessions left and what is owed', function () {
    app(CurrentOrganization::class)->run($this->gym, fn (): Payment => Payment::receive($this->pack, Money::of('2,000'), PaymentMethod::Cash, null, $this->branch, CarbonImmutable::parse('2026-12-01'), $this->trainer));
    TrainingSession::factory()->for($this->pack, 'pack')->status(TrainingSessionStatus::Done)->create(['starts_at' => CarbonImmutable::parse('2026-11-30 07:00')]);
    TrainingSession::factory()->for($this->pack, 'pack')->create();
    actingAsMember($this->tigist);

    $this->getJson(myTraining('training.index'))
        ->assertOk()
        ->assertJsonPath('data.0.package.name', '10 sessions')
        ->assertJsonPath('data.0.trainer.name', 'Abebe Kebede')
        ->assertJsonPath('data.0.status', 'active')
        ->assertJsonPath('data.0.sessions', ['count' => 10, 'used' => 1, 'booked' => 1, 'left_to_book' => 8])
        ->assertJsonPath('data.0.balance_due.amount_minor', 400000)
        ->assertJsonMissingPath('data.0.session_list');

    $this->getJson(myTraining('training.show', ['training_pack' => $this->pack->id]))
        ->assertOk()
        ->assertJsonCount(2, 'data.session_list')
        ->assertJsonPath('data.session_list.0.status', 'booked')
        ->assertJsonPath('data.session_list.0.can_cancel', true);
});

it('asks for a session for the trainer to confirm, telling the trainer', function () {
    actingAsMember($this->tigist);

    $this->postJson(myTraining('training.sessions.store', ['training_pack' => $this->pack->id]), ['starts_at' => '2026-12-03T18:00:00+03:00', 'minutes' => 60])
        ->assertCreated()
        ->assertJsonPath('data.status', 'requested')
        ->assertJsonPath('data.starts_at', '2026-12-03T18:00:00+03:00')
        ->assertJsonPath('data.asked_for_in_the_app', true);

    Notification::assertSentTo($this->trainer, MemberAskedForSession::class);
});

it('refuses a time already passed, a length not offered, and another member\'s training', function () {
    actingAsMember($this->tigist);

    $this->postJson(myTraining('training.sessions.store', ['training_pack' => $this->pack->id]), ['starts_at' => '2026-12-01T08:00:00+03:00', 'minutes' => 60])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['starts_at']);

    $this->postJson(myTraining('training.sessions.store', ['training_pack' => $this->pack->id]), ['starts_at' => '2026-12-03T18:00:00+03:00', 'minutes' => 50])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['minutes']);

    $theirs = TrainingPack::factory()->for(Member::factory()->for($this->branch, 'homeBranch'))->create();

    $this->postJson(myTraining('training.sessions.store', ['training_pack' => $theirs->id]), ['starts_at' => '2026-12-03T18:00:00+03:00', 'minutes' => 60])
        ->assertNotFound();
});

it('cancels a booked session up to 12 hours before, telling the trainer, and refuses later', function () {
    $tomorrow = TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => CarbonImmutable::parse('2026-12-02 07:00', 'Africa/Addis_Ababa')->utc()]);
    $tonight = TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => CarbonImmutable::parse('2026-12-01 18:00', 'Africa/Addis_Ababa')->utc()]);
    actingAsMember($this->tigist);

    $this->postJson(myTraining('training-sessions.cancel', ['training_session' => $tomorrow->id]))
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    Notification::assertSentTo($this->trainer, MemberCancelledSession::class);

    $this->postJson(myTraining('training-sessions.cancel', ['training_session' => $tonight->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['training_session']);

    expect($tonight->refresh()->status)->toBe(TrainingSessionStatus::Booked);
});
