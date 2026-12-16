<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\CashHandover;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Notification::fake();
    Storage::fake((string) config('filesystems.photos_disk'));
    $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('5,000')]);
    $membership = Membership::sell(Member::factory()->for($this->main, 'homeBranch')->create(), $plan, CarbonImmutable::parse('2026-12-16'), $this->hana);
    Payment::receive($membership, Money::of('5,000'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-16'), $this->hana);
    $this->url = fn (string $name, array $parameters = []) => route("api.v1.organizations.{$name}", ['organization' => 'demo-gym', ...$parameters]);
});

it('hands cash to a person and banks it with a slip, and the drawer shows what was handed over', function () {
    $this->postJson(($this->url)('cash-handovers.store'), ['branch_id' => $this->main->id, 'amount' => '3,000', 'kind' => 'to_staff', 'to_staff_id' => $this->owner->id])
        ->assertCreated()
        ->assertJsonPath('data.status', 'waiting')
        ->assertJsonPath('data.to.id', $this->owner->id);

    $this->post(($this->url)('cash-handovers.store'), ['branch_id' => $this->main->id, 'amount' => '1,000', 'kind' => 'banked', 'bank_reference' => 'CBE-77', 'slip' => UploadedFile::fake()->image('slip.jpg')], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'banked');
    expect(CashHandover::query()->where('kind', 'banked')->sole()->slip_path)->not->toBeNull();

    $this->getJson(($this->url)('cash-counts.expected'))
        ->assertOk()
        ->assertJsonPath('data.0.handed_over.amount_minor', 400000)
        ->assertJsonPath('data.0.expected.amount_minor', 100000);
});

it('refuses banking without a reference and handing to someone who doesn\'t take cash', function () {
    $trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);

    $this->postJson(($this->url)('cash-handovers.store'), ['branch_id' => $this->main->id, 'amount' => '100', 'kind' => 'banked'])
        ->assertUnprocessable()->assertJsonValidationErrors(['bank_reference']);
    $this->postJson(($this->url)('cash-handovers.store'), ['branch_id' => $this->main->id, 'amount' => '100', 'kind' => 'to_staff', 'to_staff_id' => $trainer->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['to_staff_id']);
});

it('lets the person handed cash confirm it, the giver cancel until then, and no one else either', function () {
    $first = CashHandover::handTo($this->hana, $this->main, Money::of('1,000'), $this->owner);
    $second = CashHandover::handTo($this->hana, $this->main, Money::of('500'), $this->owner);

    $this->postJson(($this->url)('cash-handovers.confirm', ['cash_handover' => $first->id]))->assertForbidden();
    $this->postJson(($this->url)('cash-handovers.cancel', ['cash_handover' => $second->id]), ['reason' => 'Wrong amount.'])
        ->assertOk()->assertJsonPath('data.status', 'cancelled');

    Sanctum::actingAs($this->owner->user);

    $this->postJson(($this->url)('cash-handovers.confirm', ['cash_handover' => $first->id]))
        ->assertOk()->assertJsonPath('data.status', 'confirmed');
    $this->postJson(($this->url)('cash-handovers.confirm', ['cash_handover' => $first->id]))
        ->assertUnprocessable()->assertJsonValidationErrors(['cash_handover']);
    $this->getJson(($this->url)('cash-handovers.index', ['status' => 'confirmed']))->assertOk()->assertJsonCount(1, 'data');
});

it('keeps handovers from trainers', function () {
    actingAsStaff($this->gym, StaffRole::Trainer);

    $this->getJson(($this->url)('cash-handovers.index'))->assertForbidden();
});
