<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;

beforeEach(function () {
    $this->gym = Organization::factory()->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->bole, 'homeBranch')->create();
    $this->staff = actingAsStaff($this->gym, StaffRole::Owner);
    $this->url = "/api/v1/organizations/{$this->gym->slug}";
    $this->putOn = fn (array $features, array $limits = []) => GymSubscription::start($this->gym, new SubscriptionTerms(PlatformPlan::factory()->including($features, $limits)->create(['name' => 'Starter'])));
});

it('refuses to start anything in a feature the plan lacks, with a code', function (string $method, string $path, Feature $feature) {
    ($this->putOn)(array_values(array_filter(Feature::cases(), fn (Feature $other): bool => $other !== $feature)));
    $path = strtr($path, ['{member}' => $this->member->id, '{staff}' => $this->staff->id]);

    $this->json($method, "{$this->url}/{$path}")
        ->assertForbidden()
        ->assertExactJson(['message' => "The gym's platform plan doesn't include this: {$feature->label()}. An owner can ask for a bigger plan.", 'code' => 'NOT_IN_PACKAGE']);
})->with([
    'class pass' => ['post', 'class-passes', Feature::Classes],
    'weekly class' => ['post', 'class-schedules', Feature::Classes],
    'class' => ['post', 'group-classes', Feature::Classes],
    'training' => ['post', 'training-packs', Feature::Training],
    'measurements' => ['post', 'members/{member}/measurements', Feature::Progress],
    'goal' => ['post', 'members/{member}/goals', Feature::Progress],
    'a day\'s shifts' => ['put', 'staff/{staff}/shifts', Feature::Shifts],
    'a week\'s shifts' => ['put', 'staff/{staff}/week', Feature::Shifts],
    'clocking in' => ['post', 'clock-in', Feature::Shifts],
    'a clock-in by hand' => ['post', 'clock-ins', Feature::Shifts],
    'shop sale' => ['post', 'shop-sales', Feature::Shop],
    'delivery' => ['post', 'stock/deliveries', Feature::Shop],
    'invoice' => ['post', 'invoices', Feature::Invoices],
    'repeating invoice' => ['post', 'repeating-invoices', Feature::Invoices],
    'Chapa account' => ['put', 'chapa-account', Feature::OnlinePayments],
    'audience' => ['post', 'audiences', Feature::Offers],
    'discount group' => ['post', 'discount-groups', Feature::Offers],
    'a member\'s group' => ['put', 'members/{member}/discount-group', Feature::Offers],
    'a member\'s code' => ['post', 'members/{member}/promo-codes', Feature::Offers],
    'offer' => ['post', 'promo-code-offers', Feature::Offers],
    'promo code' => ['post', 'promo-codes', Feature::Offers],
    'repeating announcement' => ['post', 'repeating-announcements', Feature::Offers],
    'repeating offer' => ['post', 'repeating-offers', Feature::Offers],
    'scheduled offer' => ['post', 'scheduled-offers', Feature::Offers],
    'lead' => ['post', 'leads', Feature::Leads],
]);

it('hides the lists, reports and insights of what the gym has nothing of', function (string $path) {
    ($this->putOn)([]);

    $this->getJson("{$this->url}/{$path}")->assertForbidden()->assertJsonPath('code', 'NOT_IN_PACKAGE');
})->with([
    'class-types', 'group-classes', 'class-pass-types', 'class-passes', 'training-packages', 'training-packs', 'products', 'shop-sales', 'stock',
    'invoices', 'repeating-invoices', 'payment-links', 'promo-codes', 'discount-groups', 'scheduled-offers', 'repeating-offers', 'audiences', 'leads',
    'class-schedules', 'training-sessions', 'trainer-pay', 'charges', 'repeating-announcements', 'chapa-account', 'staff-pay', 'my-pay',
    'rota', 'my-shifts', 'clock-in', 'clock-ins', 'staff-hours', 'staff-hours/mine', 'staff-in-now', 'insights/revenue', 'reports/insights/revenue',
    'reports/shop-sales', 'reports/stock', 'reports/overdue-invoices', 'reports/referrals', 'reports/leads', 'reports/staff-hours',
]);

it('says on the settings what the plan includes, what is only finished and the limits', function () {
    PromoCode::factory()->for($this->gym)->create();
    ($this->putOn)([Feature::Classes], [Limit::Members->value => 100]);

    $this->getJson("{$this->url}/settings")
        ->assertOk()
        ->assertJsonPath('data.package.plan', 'Starter')
        ->assertJsonPath('data.package.features.'.Feature::Classes->value, 'included')
        ->assertJsonPath('data.package.features.'.Feature::Offers->value, 'finishing')
        ->assertJsonPath('data.package.features.'.Feature::Shop->value, 'not_included')
        ->assertJsonPath('data.package.limits.'.Limit::Members->value, ['most' => 100, 'now' => 0])
        ->assertJsonPath('data.package.limits.'.Limit::Branches->value, ['most' => null, 'now' => 1]);
});

it('refuses settings of features the plan lacks, and changes none of the rest', function (array $settings) {
    ($this->putOn)([]);

    $this->patchJson("{$this->url}/settings", ['message_language' => 'am', ...$settings])->assertForbidden()->assertJsonPath('code', 'NOT_IN_PACKAGE');

    expect($this->gym->refresh()->message_language->value)->toBe('en');
})->with([
    'refer a friend' => [['refer_a_friend' => ['reward' => null]]],
    'shifts' => [['shifts' => ['late_after_minutes' => 15]]],
]);
