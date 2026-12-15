<?php

declare(strict_types=1);

use App\Domains\Announcements\Enums\AnnouncementStatus;
use App\Domains\Announcements\Models\Announcement;
use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Models\Audience;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\Repeats\Repetition;
use App\Notifications\AnnouncementMade;
use App\Notifications\RepeatStopped;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('1,500')]);
    $this->lapsed = Member::factory()->for($this->main, 'homeBranch')->create();
    Membership::factory()->for($this->lapsed)->for($plan)->create(['starts_on' => '2026-10-01', 'ends_on' => '2026-11-01']);
    $this->audience = Audience::named($this->owner, 'To win back', new AudienceRules(toWinBack: true));
    $this->mondays = RepeatingAnnouncement::start($this->owner, $this->audience, new Repetition('weekly', 3, '09:00', 'Africa/Addis_Ababa', '2026-12-15'), 'We miss you', 'Come back this week.');
});

it('makes each weekly run a day ahead, sent to the audience when it goes', function () {
    app(CurrentOrganization::class)->clear();
    $this->artisan('repeats:make-due')->expectsOutput('Made 1 run.');
    $this->artisan('repeats:make-due')->expectsOutput('Made 0 runs.');

    $this->travelTo(CarbonImmutable::parse('2026-12-16 09:01', 'Africa/Addis_Ababa'));
    $this->artisan('announcements:send-due');
    actingAsOrganization($this->gym);

    $run = Announcement::query()->sole();
    expect($run->repeating_announcement_id)->toBe($this->mondays->id)
        ->and($run->audience_id)->toBe($this->audience->id)
        ->and($run->status())->toBe(AnnouncementStatus::Sent)
        ->and($this->mondays->fresh()->next_run_at?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2026-12-23 09:00');
    Notification::assertSentTo($this->lapsed, AnnouncementMade::class);
});

it('cancels the run made when stopped, and stops by itself when its audience is archived', function () {
    $this->mondays->makeNextRun();
    $this->mondays->stop();

    expect(Announcement::query()->sole()->status())->toBe(AnnouncementStatus::Cancelled);

    $other = RepeatingAnnouncement::start($this->owner, $this->audience, new Repetition('monthly', 16, '09:00', 'Africa/Addis_Ababa', '2026-12-15'), 'Monthly', 'Hello.');
    $this->audience->delete();

    expect($other->makeNextRun())->toBeNull()
        ->and($other->fresh()->stopped_at)->not->toBeNull();
    Notification::assertSentTo($this->owner, RepeatStopped::class, fn (RepeatStopped $message): bool => $message->toArray($this->owner)['data'] === ['repeating_announcement_id' => (string) $other->id]);
});
