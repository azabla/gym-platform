<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Payment;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoPlanChangeSeeder;
use Illuminate\Support\Facades\Notification;

it('has one member who changed plans and owes the rest, adds nothing when run again, and tells nobody', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->seed();
    Notification::fake();
    $this->seed(DemoPlanChangeSeeder::class);
    $this->seed(DemoPlanChangeSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $old = Membership::query()->with(['member', 'plan', 'changedTo.plan'])->whereNotNull('changed_to_id')->sole();

    // Sold on 12 December for 31 days, 19 of them left: 1,532 of its 2,500 ETB.
    expect($old->member?->full_name)->toBe('Helen Mulugeta')
        ->and($old->plan?->name)->toBe('Monthly')
        ->and($old->ends_on->toDateString())->toBe('2026-12-23')
        ->and($old->unusedValue())->toEqual(Money::of('1,532'))
        ->and($old->changedTo?->plan?->name)->toBe('3 Months')
        ->and(Payment::balanceOf($old->changedTo)->balanceDue)->toEqual(Money::of('4,968'));

    Notification::assertNothingSent();
});
