<?php

declare(strict_types=1);

use App\Dashboards\JobsThatFailed;
use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\Models\PlatformActivity;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Identity\Notifications\SignInCodeNotification;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Filament\Admin\Widgets\FailedJobs;
use App\Notifications\VisitDenied;
use App\Reports\PlatformLogText;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Contracts\Database\ModelIdentifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Trying failed jobs again and removing them (ADR 0084).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:30', 'Africa/Addis_Ababa'));
    config(['queue.default' => 'database']);
    $this->fails = function (string $job, CarbonImmutable $at, string $error = 'RuntimeException', string $command = 'O:8:"stdClass":0:{}'): void {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['uuid' => (string) Str::uuid(), 'displayName' => $job, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => ['commandName' => $job, 'command' => $command]]),
            'exception' => $error.': It failed for Hana.',
            'failed_at' => $at->utc(),
        ]);
    };
    $this->keyOf = fn (string $job): string => collect(app(JobsThatFailed::class)->kinds())->firstWhere('job', $job)['__key'];
    $this->work = fn () => $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--tries' => 1, '--memory' => 4096]);
});

it('sends a message that failed once more, and logs who did it', function () {
    fakePushes();
    $member = Member::factory()->create();
    app(CurrentOrganization::class)->run($member->organization, function () use ($member): void {
        $member->notify(VisitDenied::for(CheckIn::factory()->for($member)->create()));
    });
    app(CurrentOrganization::class)->clear();

    foreach (DB::table('jobs')->get() as $job) {
        DB::table('failed_jobs')->insert(['uuid' => json_decode($job->payload)->uuid, 'connection' => 'database', 'queue' => 'default', 'payload' => $job->payload, 'exception' => 'RuntimeException: It failed.', 'failed_at' => now()]);
    }

    DB::table('jobs')->delete();
    $admin = actingAsPlatformAdminInPanel();

    Livewire::test(FailedJobs::class)
        ->callAction(TestAction::make('tryAgain')->table(($this->keyOf)('VisitDenied')))
        ->assertNotified();
    ($this->work)();

    $line = PlatformActivity::query()->sole();
    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and($member->notifications()->count())->toBe(1)
        ->and($line->action)->toBe(PlatformAction::FailedJobsTriedAgain)
        ->and($line->user_id)->toBe($admin->id)
        ->and(PlatformLogText::of($line))->toBe('VisitDenied, RuntimeException: 2');
});

it('tries only those of the last 24 hours, and says how many are too old', function () {
    ($this->fails)(VisitDenied::class, CarbonImmutable::now()->subHours(23));
    ($this->fails)(VisitDenied::class, CarbonImmutable::now()->subHours(25));
    ($this->fails)(VisitDenied::class, CarbonImmutable::now()->subHour(), error: 'LogicException');
    actingAsPlatformAdminInPanel();
    $kind = collect(app(JobsThatFailed::class)->kinds())->firstWhere('error', 'RuntimeException');

    Livewire::test(FailedJobs::class)
        ->mountAction(TestAction::make('tryAgain')->table($kind['__key']))
        ->assertMountedActionModalSee(['Puts 1 job back in the queue.', '1 failed more than 24 hours ago and is left'])
        ->callMountedAction();

    expect(DB::table('jobs')->count())->toBe(1)
        ->and(collect(app(JobsThatFailed::class)->kinds())->pluck('times', 'error')->all())->toBe(['LogicException' => 1, 'RuntimeException' => 1]);
});

it('tries the others when one can\'t be read any more, and leaves that one', function () {
    $branches = new ModelIdentifier(Member::class, [Member::factory()->create()->id], ['homeBranch'], 'pgsql');
    $command = str_replace('O:8:"stdClass"', 'O:48:"Illuminate\\Notifications\\SendQueuedNotifications"', serialize((object) ['notifiables' => $branches]));
    ($this->fails)(VisitDenied::class, CarbonImmutable::now()->subMinutes(2), command: $command);
    ($this->fails)(VisitDenied::class, CarbonImmutable::now()->subMinute());
    app(CurrentOrganization::class)->clear();
    actingAsPlatformAdminInPanel();

    Livewire::test(FailedJobs::class)
        ->callAction(TestAction::make('tryAgain')->table(($this->keyOf)('VisitDenied')))
        ->assertNotified('1 job can\'t be tried again');

    expect(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and(PlatformLogText::of(PlatformActivity::query()->sole()))->toBe('VisitDenied, RuntimeException: 1');
});

it('never tries a sign-in code again, but removes it', function () {
    ($this->fails)(SignInCodeNotification::class, CarbonImmutable::now()->subMinute());
    actingAsPlatformAdminInPanel();
    $key = ($this->keyOf)('SignInCodeNotification');

    expect(app(JobsThatFailed::class)->tryAgain($key, null)['tried'])->toBe(0)
        ->and(PlatformActivity::query()->count())->toBe(0);

    Livewire::test(FailedJobs::class)
        ->assertActionHidden(TestAction::make('tryAgain')->table($key))
        ->callAction(TestAction::make('remove')->table($key));

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(PlatformActivity::query()->sole()->action)->toBe(PlatformAction::FailedJobsRemoved);
});

it('lets a support admin only look', function () {
    ($this->fails)(VisitDenied::class, CarbonImmutable::now());
    actingAsPlatformAdminInPanel(PlatformRole::Support);
    $key = ($this->keyOf)('VisitDenied');

    $widget = Livewire::test(FailedJobs::class)
        ->assertSee('VisitDenied')
        ->assertActionHidden(TestAction::make('tryAgain')->table($key))
        ->assertActionHidden(TestAction::make('remove')->table($key));
    $widget->call('mountTableAction', 'remove', $key)->call('callMountedAction');

    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(PlatformActivity::query()->count())->toBe(0);
});

it('does nothing the second time', function () {
    ($this->fails)(VisitDenied::class, CarbonImmutable::now());
    $key = ($this->keyOf)('VisitDenied');

    expect(app(JobsThatFailed::class)->tryAgain($key, null)['tried'])->toBe(1)
        ->and(app(JobsThatFailed::class)->tryAgain($key, null)['tried'])->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(1);
});

it('deletes failed jobs after 30 days', function () {
    ($this->fails)(VisitDenied::class, CarbonImmutable::now()->subDays(31));
    ($this->fails)(VisitDenied::class, CarbonImmutable::now()->subDays(29));

    $this->artisan('queue:prune-failed', ['--hours' => 30 * 24])->assertSuccessful();

    expect(DB::table('failed_jobs')->count())->toBe(1);
});
