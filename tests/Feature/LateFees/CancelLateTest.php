<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\MissedFeeKind;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\MissedFee;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Resources\GroupClasses\Pages\ViewGroupClass;
use App\Filament\Staff\Resources\GroupClasses\RelationManagers\BookingsRelationManager;
use App\Filament\Staff\Resources\Invoices\Pages\ListInvoices;
use App\Notifications\InvoiceSent;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Cancelling a class or a training session too late to be free (ADR 0087):
 * members agree to the fee in the app, and staff may leave it off.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->branch = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->passType = ClassPassType::factory()->for($this->gym)->create(['classes_count' => 5]);
    $this->member = function (string $phone): Member {
        $member = Member::factory()->for($this->branch, 'homeBranch')->create(['phone' => $phone]);
        ClassPass::factory()->for($member)->ofType($this->passType)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-30']);

        return $member;
    };
    $this->setFees = fn (int $class, int $session = 0) => GymRules::of($this->gym)->set(['class_late_cancel_fee' => $class, 'session_late_cancel_fee' => $session], $this->owner);
    ($this->setFees)(10000, 15000);
    $this->hana = ($this->member)('0922 34 56 78');
    $this->yoga = GroupClass::factory()->for($this->branch)->for(ClassType::factory()->for($this->gym)->create(['name' => 'Yoga']), 'classType')
        ->create(['starts_at' => CarbonImmutable::parse('2026-12-02 18:00', 'Africa/Addis_Ababa')->utc(), 'capacity' => 1]);
    $this->at = fn (string $local) => $this->travelTo(CarbonImmutable::parse($local, 'Africa/Addis_Ababa'));
    $this->booking = $this->yoga->book($this->hana, null, CarbonImmutable::now());
    $this->cancelInTheApp = fn (ClassBooking $booking, array $data = []) => $this->postJson("/api/v1/me/gyms/demo-gym/class-bookings/{$booking->id}/cancel", $data);
    $this->session = fn (): TrainingSession => TrainingPack::factory()->for($this->hana)->for($this->branch)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-30'])
        ->book(CarbonImmutable::parse('2026-12-02 18:00', 'Africa/Addis_Ababa'), 60, $this->owner, CarbonImmutable::now());
});

it('is free until the cancel time, and costs the agreed fee a minute later, the place going to the next', function () {
    $waiting = $this->yoga->book(($this->member)('0911 11 11 11'), null, CarbonImmutable::now());
    actingAsMember($this->hana);

    ($this->at)('2026-12-02 16:00');
    $this->getJson('/api/v1/me/gyms/demo-gym/class-bookings')->assertOk()
        ->assertJsonPath('data.0.can_cancel', true)
        ->assertJsonPath('data.0.cancel_fee_now', null)
        ->assertJsonPath('data.0.late_cancel_fee.amount_minor', 10000);

    ($this->at)('2026-12-02 16:01');
    $this->getJson('/api/v1/me/gyms/demo-gym/class-bookings')
        ->assertJsonPath('data.0.can_cancel', false)
        ->assertJsonPath('data.0.cancel_fee_now.amount_minor', 10000);

    ($this->cancelInTheApp)($this->booking)->assertJsonValidationErrors(['fee' => 'It is too late to cancel free. Cancelling now costs 100.00 ETB.']);
    expect($this->booking->refresh()->status->value)->toBe('booked')->and(Invoice::query()->count())->toBe(0);

    ($this->cancelInTheApp)($this->booking, ['fee' => '100.00'])->assertOk()->assertJsonPath('data.status', 'cancelled');

    actingAsOrganization($this->gym);
    $invoice = Invoice::query()->with('lines')->sole();
    expect($invoice->lines->sole()->description)->toBe('Late cancel: Yoga, Wed 2 Dec 18:00')
        ->and($invoice->total->toDecimal())->toBe('100.00')
        ->and($invoice->due_on?->toDateString())->toBe('2026-12-09')
        ->and($invoice->issued_by_staff_id)->toBeNull()
        ->and($invoice->branch_id)->toBe($this->branch->id)
        ->and($waiting->refresh()->status->value)->toBe('booked')
        ->and(MissedFee::query()->sole())->kind->toBe(MissedFeeKind::LateCancel)->invoice_id->toBe($invoice->id)->class_booking_id->toBe($this->booking->id);
    Notification::assertSentTo($this->hana, InvoiceSent::class);

    actingAsMember($this->hana);
    ($this->cancelInTheApp)($this->booking, ['fee' => '100.00'])->assertJsonValidationErrors(['class_booking']);
    actingAsOrganization($this->gym);
    expect(Invoice::query()->count())->toBe(1);
});

it('charges nothing when cancelled in time, even if the app sent a fee', function () {
    actingAsMember($this->hana);
    ($this->cancelInTheApp)($this->booking, ['fee' => '100.00'])->assertOk();

    actingAsOrganization($this->gym);
    expect(Invoice::query()->count())->toBe(0)->and(MissedFee::query()->count())->toBe(0);
});

it('asks again when the fee came down while the member looked', function () {
    ($this->at)('2026-12-02 17:00');
    ($this->setFees)(4000);
    actingAsMember($this->hana);

    ($this->cancelInTheApp)($this->booking, ['fee' => '100.00'])->assertJsonValidationErrors(['fee' => '40.00 ETB']);
    ($this->cancelInTheApp)($this->booking, ['fee' => '40'])->assertOk();
    actingAsOrganization($this->gym);
    expect(Invoice::query()->sole()->total->toDecimal())->toBe('40.00');
});

it('refuses a late cancel as before at a gym with no fee, or without invoices', function (Closure $without) {
    $without->call($this);
    ($this->at)('2026-12-02 17:00');
    actingAsMember($this->hana);

    ($this->cancelInTheApp)($this->booking, ['fee' => '100.00'])->assertJsonValidationErrors(['class_booking' => 'Call the gym.']);
})->with([
    'no fee' => [fn () => ($this->setFees)(0)],
    'no invoices' => [fn () => HiddenFeature::setTo($this->gym, [Feature::Invoices], $this->owner)],
]);

it('doesn\'t let anyone pay to cancel a class that has started', function () {
    ($this->at)('2026-12-02 18:01');
    actingAsMember($this->hana);

    ($this->cancelInTheApp)($this->booking, ['fee' => '100.00'])->assertJsonValidationErrors(['group_class']);
    actingAsOrganization($this->gym);
    expect(Invoice::query()->count())->toBe(0);
});

it('charges for training sessions too, giving the session back', function () {
    $session = ($this->session)();
    ($this->at)('2026-12-02 17:30');
    actingAsMember($this->hana);
    $url = "/api/v1/me/gyms/demo-gym/training-sessions/{$session->id}/cancel";

    $this->postJson($url)->assertJsonValidationErrors(['fee' => '150.00 ETB']);
    $this->postJson($url, ['fee' => '150.00'])->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancel_fee_now', null);

    actingAsOrganization($this->gym);
    expect(Invoice::query()->with('lines')->sole()->lines->sole()->description)->toStartWith('Late cancel: Training with ')
        ->and($session->pack()->firstOrFail()->sessionsHeld())->toBe(0);
});

it('writes the invoice in the member\'s language', function () {
    $this->gym->forceFill(['message_language' => 'am'])->save();
    ($this->at)('2026-12-02 17:00');
    actingAsMember($this->hana->refresh());
    ($this->cancelInTheApp)($this->booking, ['fee' => '100.00'])->assertOk();

    actingAsOrganization($this->gym);
    expect(Invoice::query()->with('lines')->sole()->lines->sole()->description)->toStartWith('ዘግይቶ መሰረዝ፦ Yoga፣ ');
});

it('charges at the desk unless staff leave it off, which the money log keeps', function (bool $charge) {
    ($this->at)('2026-12-02 17:00');
    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(BookingsRelationManager::class, ['ownerRecord' => $this->yoga, 'pageClass' => ViewGroupClass::class])
        ->mountTableAction('cancelBooking', $this->booking)
        ->assertMountedActionModalSee('Charge the late cancel fee: 100.00 ETB')
        ->assertTableActionDataSet(['charge_fee' => true])
        ->setTableActionData(['charge_fee' => $charge])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect($this->booking->refresh()->status->value)->toBe('cancelled')
        ->and(Invoice::query()->count())->toBe($charge ? 1 : 0)
        ->and(MissedFee::query()->sole()->left_off_by_staff_id === null)->toBe($charge);

    $leftOff = ActivityRecord::query()->where('action', ActivityAction::MissedFeeLeftOff)->get();
    expect($leftOff)->toHaveCount($charge ? 0 : 1);

    if (! $charge) {
        expect(MoneyLogText::of($leftOff->sole()))->toBe("100.00 ETB not charged to {$this->hana->full_name} (Late cancel: Yoga, Wed 2 Dec 18:00)");
    }
})->with(['charged' => true, 'left off' => false]);

it('doesn\'t ask at the desk while cancelling is free', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(BookingsRelationManager::class, ['ownerRecord' => $this->yoga, 'pageClass' => ViewGroupClass::class])
        ->mountTableAction('cancelBooking', $this->booking)
        ->assertMountedActionModalDontSee('Charge the late cancel fee')
        ->callMountedTableAction();

    expect($this->booking->refresh()->status->value)->toBe('cancelled')->and(MissedFee::query()->count())->toBe(0);
});

it('charges in the staff API unless told not to', function (array $data, int $invoices) {
    $session = ($this->session)();
    ($this->at)('2026-12-02 17:00');
    actingAsStaff($this->gym, StaffRole::Owner);

    $this->getJson("/api/v1/organizations/demo-gym/group-classes/{$this->yoga->id}")->assertJsonPath('data.bookings.0.cancel_fee_now.amount_minor', 10000);
    $this->postJson("/api/v1/organizations/demo-gym/class-bookings/{$this->booking->id}/cancel", $data)->assertOk();
    $this->postJson("/api/v1/organizations/demo-gym/training-sessions/{$session->id}/cancel", $data)->assertOk();
    $answer = $this->getJson('/api/v1/organizations/demo-gym/invoices')->assertOk()->assertJsonCount($invoices, 'data');

    if ($invoices > 0) {
        $answer->assertJsonPath('data.0.issued_by', null);
    }

    actingAsOrganization($this->gym);
    expect(MissedFee::query()->count())->toBe(2);
})->with(['charged' => [[], 2], 'left off' => [['charge_fee' => false], 0]]);

it('shows such an invoice as raised by itself', function () {
    ($this->at)('2026-12-02 17:00');
    actingAsMember($this->hana);
    ($this->cancelInTheApp)($this->booking, ['fee' => '100.00'])->assertOk();
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListInvoices::class)->assertCanSeeTableRecords(Invoice::query()->get())->toggleAllTableColumns()->assertSee('By itself');
});
