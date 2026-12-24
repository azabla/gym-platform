<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Resources\Members\Pages\ListMembers;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->branch, 'homeBranch')->create(['full_name' => 'Hana Girma', 'phone' => '0911 22 33 44']);
});

it('lets an owner erase a member once the name is typed, find them while it waits, and undo it', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction('erase', ['reason' => 'Asked at the desk.', 'confirm' => 'Hana'])
        ->assertHasActionErrors(['confirm']);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction('erase', ['reason' => 'Asked at the desk.', 'confirm' => 'Hana Girma'])
        ->assertNotified('The member will be erased. They were told by SMS.');

    $member = Member::query()->withTrashed()->findOrFail($this->member->id);
    expect($member->isBeingErased())->toBeTrue();

    Livewire::test(ListMembers::class)
        ->assertCanNotSeeTableRecords([$member])
        ->filterTable('being_erased', true)
        ->assertCanSeeTableRecords([$member])
        ->assertSee('Erasing on');

    Livewire::test(ViewMember::class, ['record' => $member->getRouteKey()])
        ->assertSee('Asked at the desk.')
        ->assertActionHidden('erase')
        ->callAction('undoErasure')
        ->assertNotified('The member won\'t be erased.');

    expect($member->refresh()->trashed())->toBeFalse();
});

it('refuses while the member owes money, and keeps the action from everyone but owners', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $membership = Membership::sell($this->member, Plan::factory()->for($this->gym)->create(['price' => Money::of('3,000')]), CarbonImmutable::parse('2026-11-01'), $owner);
    Payment::receive($membership, Money::of('1,000'), PaymentMethod::Cash, null, $this->branch, CarbonImmutable::parse('2026-11-01'), $owner);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction('erase', ['reason' => 'Asked.', 'confirm' => 'Hana Girma'])
        ->assertNotified('The member still owes 2,000.00 ETB. Settle it first.');

    expect($this->member->refresh()->isBeingErased())->toBeFalse();

    actingAsStaffInPanel($this->gym, StaffRole::Manager);
    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])->assertActionHidden('erase');
});

it('erases the member on the day, keeping their money with no name, and their account if they belong nowhere else', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $user = User::factory()->withPhone('+251911223344')->create(['name' => 'Hana Girma']);
    $membership = Membership::sell($this->member, Plan::factory()->for($this->gym)->create(['price' => Money::of('1,000')]), CarbonImmutable::parse('2026-11-01'), $owner);
    Payment::receive($membership, Money::of('1,000'), PaymentMethod::Cash, null, $this->branch, CarbonImmutable::parse('2026-11-01'), $owner);
    $session = TrainingSession::factory()->for(TrainingPack::factory()->for($this->member), 'pack')->create(['note' => 'Bad knee']);
    $invoice = Invoice::raise($owner, $this->member, $this->branch, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]], note: 'Broke the mirror after the knee injury');
    $agreement = PaymentAgreement::factory()->about(TrainingPack::factory()->for($this->member)->create())->withParts(['2026-12-20' => '6000'])->create(['note' => 'Lost their job']);
    Measurement::record($this->member, CarbonImmutable::parse('2026-11-28'), ['weight' => 80], $owner);
    ProgressGoal::set($this->member, Measure::Weight, 75, null, $owner);
    $lead = Lead::factory()->for($this->gym)->create(['phone' => $this->member->phone, 'member_id' => $this->member->id, 'status' => 'joined', 'joined_at' => now()]);
    $friend = Member::factory()->for($this->branch, 'homeBranch')->create(['referred_by_member_id' => $this->member->id, 'referred_at' => now()]);
    $friendsLead = Lead::factory()->for($this->gym)->create(['referred_by_member_id' => $this->member->id]);
    $this->member->requestErasure($owner, 'Asked.');

    $this->travelTo(CarbonImmutable::parse('2026-12-28 10:00', 'Africa/Addis_Ababa'));
    $this->artisan('members:erase-due')->assertSuccessful();
    expect(DB::table('members')->where('id', $this->member->id)->value('full_name'))->toBe('Hana Girma');

    $this->travelTo(CarbonImmutable::parse('2026-12-29 03:00', 'Africa/Addis_Ababa'));
    $this->artisan('members:erase-due')->assertSuccessful();

    $row = DB::table('members')->where('id', $this->member->id)->first();
    expect($row->full_name)->toBe('Erased member')
        ->and($row->erased_at)->not->toBeNull()
        ->and(DB::table('payments')->where('membership_id', $membership->id)->value('amount_minor'))->toBe(100000)
        ->and($user->refresh()->name)->toBe('Erased')
        ->and(DB::table('training_sessions')->where('id', $session->id)->value('note'))->toBeNull()
        ->and(DB::table('invoices')->where('id', $invoice->id)->value('note'))->toBeNull()
        ->and(DB::table('payment_agreements')->where('id', $agreement->id)->value('note'))->toBeNull()
        ->and(DB::table('invoices')->where('id', $invoice->id)->value('total_minor'))->toBe(5000)
        ->and(DB::table('measurements')->where('member_id', $this->member->id)->exists())->toBeFalse()
        ->and(DB::table('progress_goals')->where('member_id', $this->member->id)->exists())->toBeFalse()
        ->and(DB::table('leads')->where('id', $lead->id)->exists())->toBeFalse()
        ->and($row->referral_code)->toBeNull()
        ->and($friend->refresh()->referred_by_member_id)->toBeNull()
        ->and($friendsLead->refresh()->referred_by_member_id)->toBeNull();
});
