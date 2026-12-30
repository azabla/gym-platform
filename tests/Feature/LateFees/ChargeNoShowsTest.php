<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\MissedFeeKind;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Fees\MissedFees;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\MissedFee;
use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

/*
 * The fee for not coming (ADR 0087): charged an hour after the member is
 * marked a no-show, once, and taken back when it isn't owed after all.
 */

beforeEach(function () {
    Notification::fake();
    $this->at = fn (string $local) => $this->travelTo(CarbonImmutable::parse($local, 'Africa/Addis_Ababa'));
    ($this->at)('2026-12-01 08:00');
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->passType = ClassPassType::factory()->for($this->gym)->create(['classes_count' => 5]);
    $this->member = function (): Member {
        $member = Member::factory()->for($this->branch, 'homeBranch')->create();
        ClassPass::factory()->for($member)->ofType($this->passType)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-30']);

        return $member;
    };
    GymRules::of($this->gym)->set(['class_late_cancel_fee' => 10000, 'class_no_show_fee' => 20000, 'session_no_show_fee' => 25000], $this->owner);
    $this->yoga = GroupClass::factory()->for($this->branch)->for(ClassType::factory()->for($this->gym)->create(['name' => 'Yoga']), 'classType')
        ->create(['starts_at' => CarbonImmutable::parse('2026-12-02 18:00', 'Africa/Addis_Ababa')->utc(), 'capacity' => 10]);
    $this->booking = $this->yoga->book(($this->member)(), null, CarbonImmutable::now());
    $this->mark = fn (ClassBookingStatus $status) => $this->booking->refresh()->mark($status, $this->owner, CarbonImmutable::now());
    $this->charge = function (string $local): int {
        ($this->at)($local);
        $this->artisan('fees:charge-no-shows')->assertSuccessful();
        actingAsOrganization($this->gym);

        return Invoice::query()->whereNull('cancelled_at')->count();
    };
});

it('charges an hour after the mark, once however often it runs', function () {
    ($this->at)('2026-12-02 19:00');
    ($this->mark)(ClassBookingStatus::NoShow);

    expect(($this->charge)('2026-12-02 19:59'))->toBe(0)
        ->and(($this->charge)('2026-12-02 20:00'))->toBe(1)
        ->and(($this->charge)('2026-12-02 20:15'))->toBe(1);

    $invoice = Invoice::query()->with('lines')->sole();
    expect($invoice->total->toDecimal())->toBe('200.00')
        ->and($invoice->lines->sole()->description)->toBe('Didn\'t come: Yoga, Wed 2 Dec 18:00')
        ->and($invoice->issued_by_staff_id)->toBeNull()
        ->and(MissedFee::query()->sole()->kind)->toBe(MissedFeeKind::NoShow);
});

it('charges everyone marked together, and those of training sessions', function () {
    $this->yoga->book(($this->member)(), null, CarbonImmutable::now());
    $session = TrainingPack::factory()->for(($this->member)())->for($this->branch)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-30'])
        ->book(CarbonImmutable::parse('2026-12-02 18:00', 'Africa/Addis_Ababa'), 60, $this->owner, CarbonImmutable::now());
    ($this->at)('2026-12-02 19:00');
    $this->yoga->markTheRestNoShow($this->owner, CarbonImmutable::now());
    $session->markNoShow($this->owner, CarbonImmutable::now());

    expect(($this->charge)('2026-12-02 20:05'))->toBe(3)
        ->and(MissedFee::query()->where('training_session_id', $session->id)->sole()->amount->toDecimal())->toBe('250.00');
});

it('charges nothing when put right within the hour, and takes an unpaid fee back after it', function () {
    ($this->at)('2026-12-02 19:00');
    ($this->mark)(ClassBookingStatus::NoShow);
    ($this->at)('2026-12-02 19:30');
    ($this->mark)(ClassBookingStatus::Attended);
    expect(($this->charge)('2026-12-02 20:30'))->toBe(0);

    ($this->mark)(ClassBookingStatus::NoShow);
    expect(($this->charge)('2026-12-02 21:30'))->toBe(1);
    ($this->mark)(ClassBookingStatus::Attended);

    expect(Invoice::query()->sole())->cancel_reason->toBe('The member came to the class.')->cancelled_by_staff_id->toBeNull();

    ($this->mark)(ClassBookingStatus::NoShow);
    expect(($this->charge)('2026-12-02 23:30'))->toBe(0);
});

it('leaves a fee something is paid on to staff', function () {
    ($this->at)('2026-12-02 19:00');
    ($this->mark)(ClassBookingStatus::NoShow);
    ($this->charge)('2026-12-02 20:00');
    Payment::receive(Invoice::query()->sole(), Money::of('50'), PaymentMethod::Cash, null, $this->branch, $this->gym->today(), $this->owner);

    ($this->mark)(ClassBookingStatus::Attended);

    expect(Invoice::query()->sole()->cancelled_at)->toBeNull()
        ->and($this->booking->refresh()->status)->toBe(ClassBookingStatus::Attended);
});

it('takes back the fee for cancelling late when the gym cancels the class itself', function () {
    $paid = $this->yoga->book(($this->member)(), null, CarbonImmutable::now());
    ($this->at)('2026-12-02 17:00');

    foreach ([$this->booking, $paid] as $booking) {
        MissedFees::cancelAsTheMember($booking, Money::of('100'), CarbonImmutable::now());
    }

    $paidInvoice = Invoice::query()->where('member_id', $paid->member_id)->sole();
    Payment::receive($paidInvoice, Money::of('100'), PaymentMethod::Cash, null, $this->branch, $this->gym->today(), $this->owner);
    $this->yoga->refresh()->cancel($this->owner, 'Power cut', CarbonImmutable::now());

    expect(Invoice::query()->where('member_id', $this->booking->member_id)->sole()->cancel_reason)->toBe('The gym cancelled the class.')
        ->and($paidInvoice->refresh()->cancelled_at)->toBeNull();
});

it('charges nobody at a paused gym, without invoices, or marked more than a week ago', function () {
    ($this->at)('2026-12-02 19:00');
    ($this->mark)(ClassBookingStatus::NoShow);

    HiddenFeature::setTo($this->gym, [Feature::Invoices], $this->owner);
    expect(($this->charge)('2026-12-02 20:00'))->toBe(0);
    HiddenFeature::setTo($this->gym, [], $this->owner);

    $admin = User::factory()->create();
    $this->gym->suspend($admin, 'Unpaid');
    expect(($this->charge)('2026-12-03 08:00'))->toBe(0);
    $this->gym->refresh()->resume($admin);

    expect(($this->charge)('2026-12-09 19:01'))->toBe(0);
});

it('charges the rest and fails when one can\'t be charged', function () {
    $this->yoga->book(($this->member)(), null, CarbonImmutable::now());
    ($this->at)('2026-12-02 19:00');
    $this->yoga->markTheRestNoShow($this->owner, CarbonImmutable::now());
    Invoice::creating(fn (Invoice $invoice) => $invoice->member_id === $this->booking->member_id ? throw new RuntimeException('Broken') : null);

    ($this->at)('2026-12-02 20:00');
    $this->artisan('fees:charge-no-shows')->assertFailed();
    actingAsOrganization($this->gym);
    expect(Invoice::query()->count())->toBe(1)->and(ClassBooking::query()->where('status', ClassBookingStatus::NoShow)->count())->toBe(2);
});
