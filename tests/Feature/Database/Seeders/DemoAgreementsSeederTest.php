<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\AgreementStatus;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoAgreementsSeeder;
use Illuminate\Support\Facades\Notification;

it('has one member late with a part and one on time, adds nothing when run again, and tells nobody', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->seed();
    Notification::fake();
    $this->seed(DemoAgreementsSeeder::class);
    $this->seed(DemoAgreementsSeeder::class);

    $gym = actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $agreements = PaymentAgreement::query()->with('member')->orderBy('id')->get();

    expect($agreements->map(fn (PaymentAgreement $agreement): string => (string) $agreement->member?->full_name)->all())->toBe(['Tigist Haile', 'Meron Assefa'])
        ->and($agreements->map(fn (PaymentAgreement $agreement): AgreementStatus => $agreement->standingOn($gym->today())->status)->all())->toBe([AgreementStatus::Late, AgreementStatus::OnTime])
        ->and($agreements[0]->standingOn($gym->today())->nextPart()->part->due_on->toDateString())->toBe('2026-12-21');

    Notification::assertNothingSent();
});
