<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;

/*
 * The gym's numbers and the features it switched off in the APIs (ADR 0082):
 * the staff app reads and changes them, and the members app is told until
 * when a booking can be cancelled.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->settings = '/api/v1/organizations/demo-gym/settings';
});

it('changes the numbers an owner sends and leaves the rest, logging it', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    $this->patchJson($this->settings, ['rules' => ['class_cancel_hours' => 6, 'membership_reminder_days' => [1, 10], 'membership_sms_day' => 10, 'session_reminder_hours' => null]])
        ->assertOk()
        ->assertJsonPath('data.rules.class_cancel_hours', 6)
        ->assertJsonPath('data.rules.membership_reminder_days', [10, 1])
        ->assertJsonPath('data.rules.membership_sms_day', 10)
        ->assertJsonPath('data.rules.session_reminder_hours', null)
        ->assertJsonPath('data.rules.session_cancel_hours', 12);

    expect(ActivityRecord::query()->where('action', ActivityAction::GymRulesSet)->count())->toBe(1);
});

it('says which number can\'t be set and changes nothing', function (array $rules, string $wrong) {
    actingAsStaff($this->gym, StaffRole::Owner);

    $this->patchJson($this->settings, ['message_language' => 'am', 'rules' => $rules])->assertUnprocessable()->assertJsonValidationErrors([$wrong]);

    expect($this->gym->refresh()->message_language->value)->toBe('en')
        ->and(GymRules::query()->count())->toBe(0);
})->with([
    'over the most' => [['class_cancel_hours' => 73], 'rules.class_cancel_hours'],
    'not a whole number' => [['inside_minutes' => '90'], 'rules.inside_minutes'],
    'can\'t be off' => [['promo_code_days' => null], 'rules.promo_code_days'],
    'four days' => [['due_reminder_days' => [4, 3, 2, 1]], 'rules.due_reminder_days'],
    'SMS on no reminder' => [['membership_sms_day' => 4], 'rules.membership_sms_day'],
    'an unknown one' => [['late_fee' => 5], 'rules'],
    'none' => [[], 'rules'],
]);

it('switches features off and on again', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    $this->patchJson($this->settings, ['hidden_features' => ['shop', 'leads']])
        ->assertOk()
        ->assertJsonPath('data.hidden_features', fn (array $hidden): bool => collect($hidden)->sort()->values()->all() === ['leads', 'shop'])
        ->assertJsonPath('data.package.features.shop', 'not_included');

    $this->patchJson($this->settings, ['hidden_features' => ['groceries']])->assertUnprocessable()->assertJsonValidationErrors(['hidden_features.0']);

    $this->patchJson($this->settings, ['hidden_features' => []])
        ->assertOk()
        ->assertJsonPath('data.hidden_features', [])
        ->assertJsonPath('data.package.features.shop', 'included');
});

it('refuses the numbers of a feature that is switched off, and changes none of the rest', function () {
    HiddenFeature::setTo($this->gym, [Feature::Classes], actingAsStaff($this->gym, StaffRole::Owner));

    $this->patchJson($this->settings, ['rules' => ['inside_minutes' => 60, 'class_cancel_hours' => 6]])->assertForbidden()->assertJsonPath('code', 'NOT_IN_PACKAGE');

    expect(GymRules::query()->count())->toBe(0);
});

it('refuses to switch off what the plan doesn\'t include', function () {
    $plan = PlatformPlan::factory()->create(['features' => [Feature::Classes]]);
    GymSubscription::factory()->for($this->gym)->for($plan, 'plan')->create();
    app(Packages::class)->forget();
    actingAsStaff($this->gym, StaffRole::Owner);

    $this->patchJson($this->settings, ['hidden_features' => ['shop']])->assertForbidden()->assertJsonPath('code', 'NOT_IN_PACKAGE');

    expect(HiddenFeature::query()->count())->toBe(0);
});

it('lets no one but owners change them', function (StaffRole $role) {
    actingAsStaff($this->gym, $role);

    $this->patchJson($this->settings, ['rules' => ['inside_minutes' => 60]])->assertForbidden();
    $this->patchJson($this->settings, ['hidden_features' => ['shop']])->assertForbidden();
})->with([StaffRole::Manager, StaffRole::Receptionist]);

it('tells the members app until when a session can be cancelled, by the gym\'s own number', function () {
    $member = Member::factory()->for($this->main, 'homeBranch')->create();
    $pack = TrainingPack::factory()->for($member)->create();
    TrainingSession::factory()->for($pack, 'pack')->create(['starts_at' => CarbonImmutable::parse('2026-12-02 12:00', 'Africa/Addis_Ababa')->utc()]);
    GymRules::of($this->gym)->set(['session_cancel_hours' => 26], null);
    actingAsMember($member);

    $this->getJson("/api/v1/me/gyms/demo-gym/training/{$pack->id}")
        ->assertOk()
        ->assertJsonPath('data.session_list.0.cancel_until', '2026-12-01T10:00:00+03:00')
        ->assertJsonPath('data.session_list.0.can_cancel', true);

    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:01', 'Africa/Addis_Ababa'));

    $this->getJson("/api/v1/me/gyms/demo-gym/training/{$pack->id}")->assertOk()->assertJsonPath('data.session_list.0.can_cancel', false);
});
