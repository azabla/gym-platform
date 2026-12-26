<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;

beforeEach(function () {
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'name' => 'Demo Gym']);
});

it('shows every staff member the gym\'s settings', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist);

    $this->getJson(route('api.v1.organizations.settings.show', ['organization' => 'demo-gym']))
        ->assertOk()
        ->assertExactJson(['data' => [
            'name' => 'Demo Gym',
            'slug' => 'demo-gym',
            'timezone' => 'Africa/Addis_Ababa',
            'message_language' => 'en',
            'refer_a_friend' => ['on' => false, 'reward' => null, 'welcome' => null],
            'pay_in_parts' => ['most_parts' => 3, 'most_days' => 30],
            'shifts' => ['late_after_minutes' => 10],
            'package' => [
                'plan' => null,
                'features' => array_fill_keys(array_column(Feature::cases(), 'value'), 'included'),
                'limits' => ['members' => ['most' => null, 'now' => 0], 'branches' => ['most' => null, 'now' => 0], 'staff' => ['most' => null, 'now' => 1]],
            ],
        ]]);
});

it('lets owners choose the language members get messages in', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    $this->patchJson(route('api.v1.organizations.settings.update', ['organization' => 'demo-gym']), ['message_language' => 'am'])
        ->assertOk()
        ->assertJsonPath('data.message_language', 'am');

    $this->patchJson(route('api.v1.organizations.settings.update', ['organization' => 'demo-gym']), ['message_language' => 'fr'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['message_language']);

    expect($this->gym->refresh()->message_language->value)->toBe('am');
});

it('lets no one but owners change the settings', function (StaffRole $role) {
    actingAsStaff($this->gym, $role);

    $this->patchJson(route('api.v1.organizations.settings.update', ['organization' => 'demo-gym']), ['message_language' => 'am'])
        ->assertForbidden();
})->with([StaffRole::Manager, StaffRole::Accountant, StaffRole::Receptionist, StaffRole::Trainer]);
