<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Tenancy\CurrentOrganization;

beforeEach(function () {
    $this->gym = Organization::factory()->create();
    $this->owner = actingAsStaff($this->gym, StaffRole::Owner);
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->url = "/api/v1/organizations/{$this->gym->slug}/branches/{$this->branch->id}/rules";
});

it('gives a branch\'s own numbers and those in force, and changes those sent', function () {
    $this->patchJson($this->url, ['rules' => ['class_cancel_hours' => 4, 'inside_minutes' => 60]])->assertOk()
        ->assertJsonPath('data.own', ['class_cancel_hours' => 4, 'session_cancel_hours' => null, 'class_late_cancel_fee' => null, 'class_no_show_fee' => null, 'session_late_cancel_fee' => null, 'session_no_show_fee' => null, 'check_in_again_minutes' => null, 'inside_minutes' => 60]);
    $this->patchJson($this->url, ['rules' => ['class_cancel_hours' => null]])->assertOk();

    $this->getJson($this->url)->assertOk()
        ->assertJsonPath('data.own.class_cancel_hours', null)
        ->assertJsonPath('data.in_force', ['class_cancel_hours' => 2, 'session_cancel_hours' => 12, 'class_late_cancel_fee' => '0.00', 'class_no_show_fee' => '0.00', 'session_late_cancel_fee' => '0.00', 'session_no_show_fee' => '0.00', 'check_in_again_minutes' => 5, 'inside_minutes' => 60]);
});

it('refuses what isn\'t allowed, saying which', function (array $rules, string $field) {
    $this->patchJson($this->url, ['rules' => $rules])->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'out of range' => [['class_cancel_hours' => 100], 'rules.class_cancel_hours'],
    'not a whole number' => [['inside_minutes' => '90'], 'rules.inside_minutes'],
    'the whole gym\'s' => [['promo_code_days' => 9], 'rules'],
    'a fee as a number' => [['class_no_show_fee' => 100], 'rules.class_no_show_fee'],
    'a fee too high' => [['class_no_show_fee' => '10,000.01'], 'rules.class_no_show_fee'],
    'nothing' => [[], 'rules'],
]);

it('refuses a number about what the gym doesn\'t use', function () {
    app(CurrentOrganization::class)->run($this->gym, fn () => HiddenFeature::setTo($this->gym, [Feature::Classes], $this->owner));

    $this->patchJson($this->url, ['rules' => ['class_cancel_hours' => 4]])->assertForbidden()->assertJsonPath('code', 'NOT_IN_PACKAGE');
});

it('lets only owners change them, and only staff of the branch see them', function () {
    actingAsStaff($this->gym, StaffRole::Manager);
    $this->getJson($this->url)->assertOk();
    $this->patchJson($this->url, ['rules' => ['class_cancel_hours' => 4]])->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Receptionist, Branch::factory()->for($this->gym)->create());
    $this->getJson($this->url)->assertForbidden();
    expect(GymRules::at($this->branch->id, $this->gym)->class_cancel_hours)->toBe(2);
});
