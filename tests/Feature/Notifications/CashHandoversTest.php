<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Models\CashHandover;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Notifications\CashHandedToYou;
use App\Notifications\MessageText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->assignToBranches($this->main);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
});

it('asks the person handed cash to confirm it, and not the bank', function () {
    $handed = CashHandover::handTo($this->hana, $this->main, Money::of('3,000'), $this->owner);
    CashHandover::bank($this->hana, $this->main, Money::of('1,000'), 'CBE-1');

    Notification::assertSentTo($this->owner, CashHandedToYou::class, function (CashHandedToYou $message) use ($handed): bool {
        $stored = $message->toArray($this->owner);

        return $stored['data'] === ['cash_handover_id' => (string) $handed->id]
            && MessageText::forStaff('staff_cash_handed_over', 'body', $stored['details'], 'en') === "{$this->hana->user->name} handed you 3,000.00 ETB at Main. Confirm you got it under Money > Handovers.";
    });
    Notification::assertSentTimes(CashHandedToYou::class, 1);
});

it('flags handovers not confirmed within a day, once, and leaves a paused gym\'s alone', function () {
    CashHandover::handTo($this->hana, $this->main, Money::of('3,000'), $this->owner);
    app(CurrentOrganization::class)->clear();

    $this->travelTo(CarbonImmutable::parse('2026-12-17 13:00', 'Africa/Addis_Ababa'));
    $this->gym->forceFill(['suspended_at' => CarbonImmutable::now()])->save();
    $this->artisan('cash-handovers:flag-unconfirmed')->expectsOutput('Flagged 0 handovers.');

    $this->gym->forceFill(['suspended_at' => null])->save();
    $this->artisan('cash-handovers:flag-unconfirmed')->expectsOutput('Flagged 1 handover.');
    $this->artisan('cash-handovers:flag-unconfirmed')->expectsOutput('Flagged 0 handovers.');

    actingAsOrganization($this->gym);
    expect(ActivityRecord::query()->where('action', ActivityAction::CashHandoverUnconfirmed)->count())->toBe(1);
});
