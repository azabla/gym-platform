<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\AgreedPartStatus;
use App\Domains\Billing\Enums\AgreementStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\AgreementRefused;
use App\Domains\Billing\Models\AgreementLimits;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create());
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->hana = Member::factory()->create(['organization_id' => $this->gym->id, 'home_branch_id' => $this->bole->id, 'full_name' => 'Hana Bekele']);
    $plan = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('1000')]);
    $this->monthly = Membership::factory()->create(['member_id' => $this->hana->id, 'plan_id' => $plan->id]);
    $this->owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $this->receptionist = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
});

/**
 * Parts as agree() takes them: ['2026-12-10' => '500', …].
 *
 * @param  array<string, string>  $parts
 * @return list<array{due_on: CarbonImmutable, amount: Money}>
 */
function partsOf(array $parts): array
{
    return array_map(
        fn (string $day, string $amount): array => ['due_on' => CarbonImmutable::parse($day), 'amount' => Money::of($amount)],
        array_keys($parts),
        array_values($parts),
    );
}

function payTowards(Membership|TrainingPack|ClassPass $sale, string $amount, Staff $by): Payment
{
    $branch = Branch::query()->firstOrFail();

    return Payment::receive($sale, Money::of($amount), PaymentMethod::Cash, null, $branch, Organization::query()->findOrFail($sale->organization_id)->today(), $by);
}

/**
 * @return array{status: AgreementStatus, parts: list<array{string, AgreedPartStatus}>, late: string, due_now: string}
 */
function standing(PaymentAgreement $agreement, Organization $gym): array
{
    $standing = $agreement->fresh()->standingOn($gym->today());

    return [
        'status' => $standing->status,
        'parts' => array_map(fn ($part): array => [$part->owed->toDecimal(), $part->status], $standing->parts),
        'late' => $standing->late->toDecimal(),
        'due_now' => $standing->dueNow->toDecimal(),
    ];
}

it('agrees parts for a membership, training and a class pass, each in the money log', function () {
    $pack = TrainingPack::factory()->create(['member_id' => $this->hana->id, 'price' => Money::of('6000')]);
    $pass = ClassPass::factory()->create(['member_id' => $this->hana->id, 'price' => Money::of('1500')]);

    PaymentAgreement::agree($this->monthly, partsOf(['2026-12-10' => '500', '2026-12-31' => '500']), $this->receptionist, ' After payday ');
    PaymentAgreement::agree($pack, partsOf(['2026-12-10' => '3000', '2027-01-09' => '3000']), $this->receptionist);
    PaymentAgreement::agree($pass, partsOf(['2026-12-10' => '700', '2026-12-20' => '800']), $this->receptionist);

    $agreement = PaymentAgreement::runningFor($this->monthly);
    $logged = ActivityRecord::query()->where('action', ActivityAction::PartsAgreed)->orderBy('id')->get();

    expect($agreement->note)->toBe('After payday')
        ->and($agreement->member_id)->toBe($this->hana->id)
        ->and($agreement->parts->map(fn ($part): string => $part->due_on->toDateString().' '.$part->amount->toDecimal())->all())->toBe(['2026-12-10 500.00', '2026-12-31 500.00'])
        ->and(PaymentAgreement::runningFor($pack)->sale()->is($pack))->toBeTrue()
        ->and(PaymentAgreement::runningFor($pass)->sale()->is($pass))->toBeTrue()
        ->and($logged)->toHaveCount(3)
        ->and($logged[0]->flagged)->toBeFalse()
        ->and($logged[0]->branch_id)->toBe($this->bole->id)
        ->and(MoneyLogText::of($logged[0]))->toBe('Hana Bekele pays 1,000.00 ETB owed on Monthly in 2 parts, the last on 31 Dec 2026');
});

it('fills the parts in order with what is paid, however much at once', function () {
    $agreement = PaymentAgreement::agree($this->monthly, partsOf(['2026-12-10' => '400', '2026-12-20' => '300', '2026-12-30' => '300']), $this->receptionist);

    expect(standing($agreement, $this->gym))->toBe([
        'status' => AgreementStatus::OnTime,
        'parts' => [['400.00', AgreedPartStatus::DueToday], ['300.00', AgreedPartStatus::Upcoming], ['300.00', AgreedPartStatus::Upcoming]],
        'late' => '0.00',
        'due_now' => '400.00',
    ]);

    $payment = payTowards($this->monthly, '500', $this->receptionist);

    expect(standing($agreement, $this->gym))->toBe([
        'status' => AgreementStatus::OnTime,
        'parts' => [['0.00', AgreedPartStatus::Paid], ['200.00', AgreedPartStatus::Upcoming], ['300.00', AgreedPartStatus::Upcoming]],
        'late' => '0.00',
        'due_now' => '200.00',
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'Africa/Addis_Ababa'));
    expect(standing($agreement, $this->gym)['status'])->toBe(AgreementStatus::OnTime);

    $this->travelTo(CarbonImmutable::parse('2026-12-30 10:00', 'Africa/Addis_Ababa'));
    expect(standing($agreement, $this->gym))->toBe([
        'status' => AgreementStatus::Late,
        'parts' => [['0.00', AgreedPartStatus::Paid], ['200.00', AgreedPartStatus::Late], ['300.00', AgreedPartStatus::DueToday]],
        'late' => '200.00',
        'due_now' => '500.00',
    ]);

    $payment->void($this->owner, 'Wrong member');
    expect(standing($agreement, $this->gym)['late'])->toBe('700.00');

    payTowards($this->monthly, '1000', $this->receptionist);
    expect(standing($agreement, $this->gym))->toMatchArray(['status' => AgreementStatus::Paid, 'late' => '0.00', 'due_now' => '0.00']);
});

it('puts money owed again from before the agreement on the first part', function () {
    $before = payTowards($this->monthly, '400', $this->receptionist);
    $agreement = PaymentAgreement::agree($this->monthly, partsOf(['2026-12-20' => '600']), $this->receptionist);
    $before->void($this->owner, 'Bounced');

    expect(standing($agreement, $this->gym)['parts'])->toBe([['1000.00', AgreedPartStatus::Upcoming]]);
});

it('ends with its sale, and with a reason when owners or managers end it', function () {
    $agreement = PaymentAgreement::agree($this->monthly, partsOf(['2026-12-10' => '500', '2026-12-20' => '500']), $this->receptionist);
    $pass = ClassPass::factory()->create(['member_id' => $this->hana->id, 'price' => Money::of('1500')]);
    $other = PaymentAgreement::agree($pass, partsOf(['2026-12-10' => '700', '2026-12-20' => '800']), $this->receptionist);

    $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', 'Africa/Addis_Ababa'));
    $this->monthly->cancel($this->owner, 'Moved away');

    expect(standing($agreement, $this->gym))->toMatchArray(['status' => AgreementStatus::Ended, 'late' => '0.00'])
        ->and(fn () => $other->end($this->owner, ' '))->toThrow(AgreementRefused::class, 'Say why the agreement ends.');

    $other->end($this->owner, 'Paying at the end of the year');

    expect(standing($other, $this->gym)['status'])->toBe(AgreementStatus::Ended)
        ->and(PaymentAgreement::runningFor($pass))->toBeNull()
        ->and(fn () => $other->fresh()->end($this->owner, 'Again'))->toThrow(AgreementRefused::class, 'already ended')
        ->and(MoneyLogText::of(ActivityRecord::query()->where('action', ActivityAction::AgreementEnded)->sole()))->toEndWith('ended: Paying at the end of the year');
});

it('refuses parts that don\'t fit what is owed', function (array $parts, string $why) {
    expect(fn () => PaymentAgreement::agree($this->monthly, partsOf($parts), $this->owner))->toThrow(AgreementRefused::class, $why)
        ->and(PaymentAgreement::query()->count())->toBe(0);
})->with([
    'one part with nothing paid' => [['2026-12-20' => '1000'], 'Agree at least two parts.'],
    'no parts' => [[], 'Agree at least two parts.'],
    'not adding up' => [['2026-12-10' => '500', '2026-12-20' => '400'], 'The parts add up to 900.00 ETB, but 1,000.00 ETB is owed.'],
    'before today' => [['2026-12-09' => '500', '2026-12-20' => '500'], 'before today'],
    'out of order' => [['2026-12-20' => '500', '2026-12-15' => '500'], 'after the one before it'],
    'nothing in a part' => [['2026-12-10' => '0', '2026-12-20' => '1000'], 'Each part needs an amount.'],
    'thirteen parts' => [array_combine(array_map(fn (int $day): string => CarbonImmutable::parse('2026-12-10')->addDays($day)->toDateString(), range(0, 12)), [...array_fill(0, 12, '50'), '400']), 'Agree 12 parts at most.'],
]);

it('refuses a sale cancelled or paid in full', function () {
    $pass = ClassPass::factory()->create(['member_id' => $this->hana->id, 'price' => Money::of('1500')]);
    payTowards($pass, '1500', $this->receptionist);
    $this->monthly->cancel($this->owner, 'Moved away');

    expect(fn () => PaymentAgreement::agree($pass, partsOf(['2026-12-10' => '700', '2026-12-20' => '800']), $this->owner))->toThrow(AgreementRefused::class, 'Nothing is owed on this.')
        ->and(fn () => PaymentAgreement::agree($this->monthly, partsOf(['2026-12-10' => '500', '2026-12-20' => '500']), $this->owner))->toThrow(AgreementRefused::class, 'This is cancelled');
});

it('keeps receptionists within the gym\'s limits, which owners and managers may go past', function () {
    $fourParts = partsOf(['2026-12-10' => '250', '2026-12-15' => '250', '2026-12-20' => '250', '2026-12-25' => '250']);
    $tooLong = partsOf(['2026-12-10' => '500', '2027-01-10' => '500']);

    expect(fn () => PaymentAgreement::agree($this->monthly, $fourParts, $this->receptionist))->toThrow(AgreementRefused::class, 'You can agree 3 parts at most.')
        ->and(fn () => PaymentAgreement::agree($this->monthly, $tooLong, $this->receptionist))->toThrow(AgreementRefused::class, '9 Jan 2027 at the latest');

    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    PaymentAgreement::agree($this->monthly, $fourParts, $manager);
    $logged = ActivityRecord::query()->where('action', ActivityAction::PartsAgreed)->sole();

    expect($logged->flagged)->toBeTrue()
        ->and(MoneyLogText::of($logged))->toEndWith('past the desk\'s limits');

    AgreementLimits::of($this->gym)->set(0, 30);
    expect(fn () => PaymentAgreement::agree($this->monthly, partsOf(['2026-12-10' => '500', '2026-12-20' => '500']), $this->receptionist))->toThrow(AgreementRefused::class, 'Only owners and managers agree parts here.');
});

it('replaces the running agreement, without letting the desk push the dates on', function () {
    $first = PaymentAgreement::agree($this->monthly, partsOf(['2026-12-10' => '500', '2026-12-25' => '500']), $this->receptionist);
    payTowards($this->monthly, '500', $this->receptionist);

    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'Africa/Addis_Ababa'));

    // 30 days from the first agreement, not from today.
    expect(fn () => PaymentAgreement::agree($this->monthly, partsOf(['2027-01-10' => '500']), $this->receptionist))->toThrow(AgreementRefused::class, '9 Jan 2027 at the latest');

    $second = PaymentAgreement::agree($this->monthly, partsOf(['2027-01-05' => '500']), $this->receptionist);

    expect($first->fresh()->ended_at)->not->toBeNull()
        ->and($first->fresh()->end_reason)->toBeNull()
        ->and(PaymentAgreement::runningFor($this->monthly)->is($second))->toBeTrue()
        ->and(MoneyLogText::of(ActivityRecord::query()->where('action', ActivityAction::PartsAgreed)->latest('id')->firstOrFail()))->toBe('Hana Bekele pays 500.00 ETB owed on Monthly in 1 part, on 5 Jan 2027 · agreed again');

    $this->travelTo(CarbonImmutable::parse('2027-01-06 10:00', 'Africa/Addis_Ababa'));
    expect(fn () => PaymentAgreement::agree($this->monthly, partsOf(['2027-01-08' => '500']), $this->receptionist))->toThrow(AgreementRefused::class, 'A part is late');

    PaymentAgreement::agree($this->monthly, partsOf(['2027-02-08' => '500']), $this->owner);
    expect(PaymentAgreement::query()->count())->toBe(3);
});

it('finds agreements by how they stand as it works them out one by one', function () {
    $make = function (array $parts, ?string $paid = null): PaymentAgreement {
        $pass = ClassPass::factory()->create(['member_id' => $this->hana->id, 'price' => Money::of('1000')]);

        if ($paid !== null) {
            payTowards($pass, $paid, $this->receptionist);
        }

        return PaymentAgreement::factory()->about($pass)->withParts($parts)->create();
    };

    $make(['2026-12-01' => '500', '2026-12-20' => '500']);
    $make(['2026-12-01' => '500', '2026-12-20' => '500'], '499');
    $make(['2026-12-01' => '500', '2026-12-20' => '500'], '500');
    $make(['2026-12-10' => '500', '2026-12-20' => '500']);
    $make(['2026-12-01' => '500', '2026-12-05' => '500'], '1000');
    $make(['2026-12-15' => '300', '2026-12-20' => '500']);
    $make(['2026-12-01' => '500', '2026-12-05' => '500'])->end($this->owner, 'Paying later');
    $cancelled = $make(['2026-12-01' => '500', '2026-12-05' => '500']);
    $cancelled->classPass->cancel($this->owner, 'Moved away');
    $refunded = $make(['2026-12-01' => '500', '2026-12-05' => '500'], '200');
    $refunded->classPass->cancel($this->owner, 'Moved away');
    Payment::refund($refunded->classPass->fresh(), Money::of('200'), PaymentMethod::Cash, null, $this->bole, $this->gym->today(), $this->owner);

    $today = $this->gym->today();
    $byStatus = [];

    foreach (PaymentAgreement::standingsOf(PaymentAgreement::query()->get()->all(), $today) as $id => $standing) {
        $byStatus[$standing->status->value][] = $id;
    }

    expect(array_map('count', $byStatus))->toEqual(['late' => 2, 'on_time' => 3, 'paid' => 1, 'ended' => 3]);

    foreach (AgreementStatus::cases() as $status) {
        expect(PaymentAgreement::query()->withStatusOn($status, $today)->orderBy('id')->pluck('id')->all())->toBe($byStatus[$status->value]);
    }
});

it('finds agreements at a branch: the member\'s for a membership, where it was sold for the rest', function () {
    $piassa = Branch::factory()->for($this->gym)->create();
    $here = PaymentAgreement::factory()->about($this->monthly)->create();
    $there = PaymentAgreement::factory()->about(TrainingPack::factory()->create(['member_id' => $this->hana->id, 'branch_id' => $piassa->id]))->create();

    expect(PaymentAgreement::query()->atBranches([$this->bole->id])->pluck('id')->all())->toBe([$here->id])
        ->and(PaymentAgreement::query()->atBranches([$piassa->id])->pluck('id')->all())->toBe([$there->id])
        ->and(PaymentAgreement::query()->atBranches(null)->count())->toBe(2)
        ->and($there->branchId())->toBe($piassa->id);
});

it('suggests equal parts in whole birr within the gym\'s limits', function () {
    $suggested = fn (int $parts): array => array_map(
        fn (array $part): string => $part['due_on']->toDateString().' '.$part['amount']->toDecimal(),
        PaymentAgreement::suggest($this->monthly, $parts),
    );

    expect($suggested(3))->toBe(['2026-12-10 334.00', '2026-12-25 333.00', '2027-01-09 333.00'])
        ->and($suggested(2))->toBe(['2026-12-10 500.00', '2027-01-09 500.00'])
        // More than the limits have room for: a month apart, for owners and managers.
        ->and($suggested(4))->toBe(['2026-12-10 250.00', '2027-01-09 250.00', '2027-02-08 250.00', '2027-03-10 250.00'])
        ->and($suggested(1))->toBe(['2027-01-09 1000.00']);

    PaymentAgreement::agree($this->monthly, PaymentAgreement::suggest($this->monthly, 3), $this->receptionist);
});

it('gives every gym 3 parts within 30 days until its owners change it, logged', function () {
    expect(AgreementLimits::of($this->gym)->only(['most_parts', 'most_days']))->toBe(['most_parts' => 3, 'most_days' => 30]);

    AgreementLimits::of($this->gym)->set(4, 60);
    AgreementLimits::of($this->gym)->set(4, 60);
    AgreementLimits::of($this->gym)->set(0, 60);

    expect(ActivityRecord::query()->where('action', ActivityAction::AgreementLimitsSet)->orderBy('id')->get()->map(MoneyLogText::of(...))->all())->toBe([
        'Paying in parts: receptionists agree 4 parts at most, within 60 days',
        'Paying in parts: only owners and managers agree parts',
    ]);
});

it('allows one running agreement a sale in the database itself', function () {
    PaymentAgreement::factory()->about($this->monthly)->create();
    PaymentAgreement::factory()->about($this->monthly)->create();
})->throws(QueryException::class, 'payment_agreements_one_running_a_membership');
