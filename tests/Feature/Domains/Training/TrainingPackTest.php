<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainingPackStatus;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create());
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->package = TrainingPackage::factory()->for($this->gym)->create(['sessions_count' => 10, 'valid_days' => 60, 'price' => Money::of('6,000')]);
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->desk = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->today = CarbonImmutable::parse('2026-12-01');
});

it('sells a package with its sessions, price and days as they are, and logs the sale', function () {
    $pack = TrainingPack::sell($this->member, $this->package, $this->trainer, $this->main, $this->today, $this->desk);
    $this->package->update(['price' => Money::of('7,000'), 'sessions_count' => 12]);

    expect($pack->refresh()->sessions_count)->toBe(10)
        ->and($pack->price)->toEqual(Money::of('6,000'))
        ->and($pack->ends_on->toDateString())->toBe('2027-01-29')
        ->and($pack->statusOn($this->today))->toBe(TrainingPackStatus::Active)
        ->and($pack->statusOn($this->today->subDay()))->toBe(TrainingPackStatus::Upcoming)
        ->and($pack->statusOn(CarbonImmutable::parse('2027-01-30')))->toBe(TrainingPackStatus::Expired)
        ->and(ActivityRecord::query()->where('action', ActivityAction::TrainingPackSold)->sole()->details)
        ->toMatchArray(['package' => $this->package->name, 'sessions' => 10, 'trainer' => $this->trainer->user->name]);
});

it('refuses an archived package, one not sold at the branch, a staff member who isn\'t a trainer there, and a past first day', function () {
    $boleOnly = TrainingPackage::factory()->for($this->gym)->create();
    $boleOnly->makeAvailableOnlyAt($this->bole);
    $boleTrainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer, 'works_at_all_branches' => false]);
    $boleTrainer->assignToBranches($this->bole);
    $archived = TrainingPackage::factory()->for($this->gym)->create();
    $archived->delete();

    $refusals = [
        TrainingPack::refusalToSell($this->member, $archived, $this->trainer, $this->main, $this->today, $this->today),
        TrainingPack::refusalToSell($this->member, $boleOnly, $this->trainer, $this->main, $this->today, $this->today),
        TrainingPack::refusalToSell($this->member, $this->package, $this->desk, $this->main, $this->today, $this->today),
        TrainingPack::refusalToSell($this->member, $this->package, $boleTrainer, $this->main, $this->today, $this->today),
        TrainingPack::refusalToSell($this->member, $this->package, $this->trainer, $this->main, $this->today->subDay(), $this->today),
    ];

    expect(array_map(fn (?TrainingRefused $refusal): ?string => $refusal?->field, $refusals))
        ->toBe(['training_package_id', 'training_package_id', 'trainer_staff_id', 'trainer_staff_id', 'starts_on'])
        ->and(TrainingPack::refusalToSell($this->member, $boleOnly, $boleTrainer, $this->bole, $this->today, $this->today))->toBeNull();

    expect(fn () => TrainingPack::sell($this->member, $archived, $this->trainer, $this->main, $this->today, $this->desk))->toThrow(TrainingRefused::class);
});

it('is paid for like a membership, naming the member, and counts in what they owe', function () {
    $pack = TrainingPack::sell($this->member, $this->package, $this->trainer, $this->main, $this->today, $this->desk);

    $payment = Payment::receive($pack, Money::of('2,000'), PaymentMethod::Cash, null, $this->main, $this->today, $this->desk);

    expect($payment->training_pack_id)->toBe($pack->id)
        ->and($payment->membership_id)->toBeNull()
        ->and($payment->member_id)->toBe($this->member->id)
        ->and($payment->paidForName())->toBe($this->package->name)
        ->and(Payment::balanceOf($pack)->balanceDue)->toEqual(Money::of('4,000'))
        ->and(Payment::balancesDueOf([$this->member->id])[$this->member->id])->toEqual(Money::of('4,000'))
        ->and(ActivityRecord::query()->where('action', ActivityAction::PaymentReceived)->sole()->subject_id)->toBe($payment->id);

    expect(fn () => Payment::receive($pack, Money::of('4,001'), PaymentMethod::Cash, null, $this->main, $this->today, $this->desk))
        ->toThrow(PaymentRefused::class);
});

it('is cancelled once, flagged in the money log, owing nothing more, and refunded up to what was paid', function () {
    $pack = TrainingPack::sell($this->member, $this->package, $this->trainer, $this->main, $this->today, $this->desk);
    Payment::receive($pack, Money::of('2,000'), PaymentMethod::Cash, null, $this->main, $this->today, $this->desk);

    expect(Payment::refusalToRefund($pack, Money::of('100'))?->field)->toBe('training_pack');

    $pack->cancel($this->desk, 'Moved away');

    expect($pack->statusOn($this->today))->toBe(TrainingPackStatus::Cancelled)
        ->and(Payment::balanceOf($pack)->balanceDue->isZero())->toBeTrue()
        ->and(Payment::refusalToReceive($pack, Money::of('100'))?->field)->toBe('training_pack')
        ->and(Payment::refusalToRefund($pack, Money::of('2,001')))->toBeInstanceOf(PaymentRefused::class)
        ->and(ActivityRecord::query()->where('action', ActivityAction::TrainingPackCancelled)->sole()->flagged)->toBeTrue();

    $refund = Payment::refund($pack, Money::of('2,000'), PaymentMethod::Cash, null, $this->main, $this->today, $this->desk);

    expect(Payment::balanceOf($pack)->amountPaid->isZero())->toBeTrue()
        ->and($refund->member_id)->toBe($this->member->id);

    expect(fn () => $pack->cancel($this->desk, 'Again'))->toThrow(TrainingRefused::class);
});

it('fills in the member of payments taken before training, from their membership', function () {
    $membership = Membership::factory()->for($this->member)->create();
    $payment = Payment::factory()->for($membership)->create(['branch_id' => $this->main->id, 'received_by_staff_id' => $this->desk->id]);

    expect($payment->member_id)->toBe($payment->membership->member_id);
});
