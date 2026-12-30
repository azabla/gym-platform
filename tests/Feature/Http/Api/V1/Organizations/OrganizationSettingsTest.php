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
            'rules' => [
                'class_cancel_hours' => 2, 'session_cancel_hours' => 12, 'class_reminder_hours' => 2, 'session_reminder_hours' => 2,
                'membership_reminder_days' => [5, 3, 1], 'membership_sms_day' => 3, 'membership_ended_message' => true,
                'pack_reminder_days' => [3, 1], 'pack_sms_day' => null, 'due_reminder_days' => [3, 0, -3], 'reminders_from_hour' => 9,
                'promo_code_days' => 30, 'welcome_code_days' => 30, 'reward_code_days' => 90,
                'check_in_again_minutes' => 5, 'inside_minutes' => 90, 'annual_leave_days' => 16, 'leave_year_starts' => 'january',
                'class_late_cancel_fee' => '0.00', 'class_no_show_fee' => '0.00', 'session_late_cancel_fee' => '0.00', 'session_no_show_fee' => '0.00',
            ],
            'hidden_features' => [],
            'package' => [
                'plan' => null,
                'features' => array_fill_keys(array_column(Feature::cases(), 'value'), 'included'),
                'limits' => ['members' => ['most' => null, 'now' => 0], 'branches' => ['most' => null, 'now' => 0], 'staff' => ['most' => null, 'now' => 1], 'sms' => ['most' => null, 'now' => 0]],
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
