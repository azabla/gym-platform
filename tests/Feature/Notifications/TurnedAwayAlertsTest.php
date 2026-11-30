<?php

declare(strict_types=1);

use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Members\Models\Member;
use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Notifications\StaffRecipients;
use App\Notifications\TurnedAwayAtTheDoor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 18:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->managerAtMain = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager, 'works_at_all_branches' => false]);
    $this->managerAtMain->assignToBranches($this->main);
    $this->managerAtBole = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager, 'works_at_all_branches' => false]);
    $this->managerAtBole->assignToBranches($this->bole);
    $this->desk = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
});

it('tells the branch\'s owners and managers when a member is turned away, once an hour for the same member', function () {
    CheckIn::atDesk($this->member, $this->main, $this->desk);
    CheckIn::atDesk($this->member, $this->main, $this->desk);

    Notification::assertSentToTimes($this->managerAtMain, TurnedAwayAtTheDoor::class, 1);
    Notification::assertSentTo($this->owner, TurnedAwayAtTheDoor::class, fn (TurnedAwayAtTheDoor $message): bool => $message->toArray($this->owner)['details']['member'] === 'Hana Girma');
    Notification::assertNotSentTo($this->managerAtBole, TurnedAwayAtTheDoor::class);
    Notification::assertNotSentTo($this->desk, TurnedAwayAtTheDoor::class);

    $this->travel(61)->minutes();
    CheckIn::atDesk($this->member, $this->main, $this->desk);

    Notification::assertSentToTimes($this->managerAtMain, TurnedAwayAtTheDoor::class, 2);
});

it('lets owners and managers choose push and SMS for it', function () {
    expect(StaffRecipients::topicsFor(StaffRole::Manager))->toContain(StaffNotificationTopic::TurnedAway)
        ->and(StaffRecipients::topicsFor(StaffRole::Receptionist))->not->toContain(StaffNotificationTopic::TurnedAway)
        ->and($this->managerAtMain->wantsPushesAbout(StaffNotificationTopic::TurnedAway))->toBeTrue()
        ->and($this->managerAtMain->wantsTextsAbout(StaffNotificationTopic::TurnedAway))->toBeFalse();
});
