<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainerRateKind;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainerRate;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->package = TrainingPackage::factory()->for($this->gym)->create(['name' => '10 sessions', 'price' => Money::of('6,000'), 'sessions_count' => 10]);
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
});

it('sells training, takes payment for it and books a session in the staff app', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist);

    $this->getJson('/api/v1/organizations/demo-gym/training-packages?branch_id='.$this->main->id)
        ->assertOk()
        ->assertJsonPath('data.0.name', '10 sessions')
        ->assertJsonPath('data.0.price_per_session.amount_minor', 60000);

    $id = $this->postJson('/api/v1/organizations/demo-gym/training-packs', [
        'member_id' => $this->member->id,
        'training_package_id' => $this->package->id,
        'trainer_staff_id' => $this->trainer->id,
        'branch_id' => $this->main->id,
    ])
        ->assertCreated()
        ->assertJsonPath('data.starts_on', '2026-12-01')
        ->assertJsonPath('data.sessions.left_to_book', 10)
        ->assertJsonPath('data.balance_due.amount_minor', 600000)
        ->json('data.id');

    $this->postJson("/api/v1/organizations/demo-gym/training-packs/{$id}/payments", ['amount' => '6,000', 'method' => PaymentMethod::Cash->value, 'branch_id' => $this->main->id])
        ->assertCreated()
        ->assertJsonPath('data.training_pack.package.name', '10 sessions')
        ->assertJsonPath('data.membership', null);

    $sessionId = $this->postJson("/api/v1/organizations/demo-gym/training-packs/{$id}/sessions", ['starts_at' => '2026-12-02T07:00:00+03:00', 'minutes' => 60])
        ->assertCreated()
        ->assertJsonPath('data.status', 'booked')
        ->assertJsonPath('data.starts_at', '2026-12-02T07:00:00+03:00')
        ->json('data.id');

    $this->getJson('/api/v1/organizations/demo-gym/training-sessions?from=2026-12-02&to=2026-12-02')
        ->assertOk()
        ->assertJsonPath('data.0.id', $sessionId);

    $this->postJson("/api/v1/organizations/demo-gym/training-sessions/{$sessionId}/done")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['training_session']);

    $this->getJson("/api/v1/organizations/demo-gym/training-packs/{$id}")
        ->assertOk()
        ->assertJsonPath('data.balance_due.amount_minor', 0)
        ->assertJsonPath('data.sessions.booked', 1);
});

it('lets a trainer mark their sessions and answer requests, without the money, and see their pay', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    TrainerRate::setFor($this->trainer, TrainerRateKind::PerSession, Money::of('250'), $owner);
    $pack = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id]);
    $started = TrainingSession::factory()->for($pack, 'pack')->create(['starts_at' => CarbonImmutable::parse('2026-12-01 07:00', 'Africa/Addis_Ababa')->utc()]);
    $asked = TrainingSession::factory()->for($pack, 'pack')->status(TrainingSessionStatus::Requested)->create(['starts_at' => CarbonImmutable::parse('2026-12-03 07:00', 'Africa/Addis_Ababa')->utc()]);
    $theirs = TrainingPack::factory()->for($this->member)->create(['training_package_id' => $this->package->id]);
    Sanctum::actingAs($this->trainer->user);

    $this->getJson('/api/v1/organizations/demo-gym/training-packs')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.price', null)
        ->assertJsonPath('data.0.balance_due', null);

    $this->getJson("/api/v1/organizations/demo-gym/training-packs/{$theirs->id}")->assertForbidden();

    $this->postJson("/api/v1/organizations/demo-gym/training-sessions/{$started->id}/done")
        ->assertOk()
        ->assertJsonPath('data.status', 'done')
        ->assertJsonPath('data.earned.amount_minor', 25000);

    $this->postJson("/api/v1/organizations/demo-gym/training-sessions/{$asked->id}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', 'booked');

    $this->getJson('/api/v1/organizations/demo-gym/trainer-pay/mine')
        ->assertOk()
        ->assertJsonPath('month', '2026-12')
        ->assertJsonPath('data.completed', 1)
        ->assertJsonPath('data.earned.amount_minor', 25000);

    $this->getJson('/api/v1/organizations/demo-gym/trainer-pay')->assertForbidden();
});

it('shows owners every trainer\'s pay, and keeps a manager to the training at their branches', function () {
    $bolePack = TrainingPack::factory()->for(Member::factory()->for($this->bole, 'homeBranch'))->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id]);
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    $this->getJson("/api/v1/organizations/demo-gym/training-packs/{$bolePack->id}")->assertForbidden();
    $this->getJson('/api/v1/organizations/demo-gym/training-packs')->assertOk()->assertJsonCount(0, 'data');

    actingAsStaff($this->gym, StaffRole::Owner);

    $this->getJson('/api/v1/organizations/demo-gym/trainer-pay?month=2026-11')
        ->assertOk()
        ->assertJsonPath('month', '2026-11')
        ->assertJsonPath('data.0.trainer.id', $this->trainer->id)
        ->assertJsonPath('data.0.rate', null)
        ->assertJsonPath('data.0.completed', 0);

    $this->postJson("/api/v1/organizations/demo-gym/training-packs/{$bolePack->id}/cancel", ['reason' => 'Moved'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancelled.reason', 'Moved');
});

it('sells training with a promo code, or a discount from owners and managers only', function () {
    $code = PromoCode::factory()->for($this->gym)->create(['code' => 'PT25', 'discount' => '25%']);
    $code->coverTraining(Coverage::All);
    $sale = ['member_id' => $this->member->id, 'training_package_id' => $this->package->id, 'trainer_staff_id' => $this->trainer->id, 'branch_id' => $this->main->id];

    actingAsStaff($this->gym, StaffRole::Receptionist);

    $this->postJson('/api/v1/organizations/demo-gym/training-packs', [...$sale, 'promo_code' => 'PT25'])
        ->assertCreated()
        ->assertJsonPath('data.price.amount_minor', 450000)
        ->assertJsonPath('data.list_price.amount_minor', 600000)
        ->assertJsonPath('data.discount_reason', 'Promo code PT25');

    $this->postJson('/api/v1/organizations/demo-gym/training-packs', [...$sale, 'discount' => '500', 'discount_reason' => 'Friend'])
        ->assertJsonValidationErrors(['discount' => 'Only owners and managers can give a discount.']);

    $this->postJson('/api/v1/organizations/demo-gym/training-packs', [...$sale, 'promo_code' => 'NOPE'])
        ->assertJsonValidationErrors(['promo_code']);

    actingAsStaff($this->gym, StaffRole::Owner);

    $this->postJson('/api/v1/organizations/demo-gym/training-packs', [...$sale, 'discount' => '10%', 'discount_reason' => 'Friend'])
        ->assertCreated()
        ->assertJsonPath('data.price.amount_minor', 540000)
        ->assertJsonPath('data.discount_reason', 'Friend');
});
