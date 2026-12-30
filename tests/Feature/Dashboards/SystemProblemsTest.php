<?php

declare(strict_types=1);

use App\Dashboards\JobsThatFailed;
use App\Dashboards\SystemProblems;
use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Notifications\Sms\SmsCounts;
use App\Filament\Admin\Pages\Health;
use App\Filament\Admin\Widgets\FailedJobs;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Problems with the system, kept by health:check, in the bar of the admin
 * panel and at /health (ADR 0084).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:30', 'Africa/Addis_Ababa'));
    $this->jobFails = fn () => DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'payload' => json_encode(['displayName' => 'App\\Notifications\\VisitDenied']),
        'exception' => 'RuntimeException: Not sent to Hana Girma.', 'failed_at' => now(),
    ]);
    $this->ran = fn (string $command, array $run) => DB::table('scheduled_runs')->upsert([['command' => $command, 'created_at' => now(), ...$run]], ['command'], array_keys($run));
    $this->found = function (): array {
        $this->artisan('health:check')->assertSuccessful();

        return array_map(fn (array $open): string => $open['problem']->text(), app(SystemProblems::class)->open());
    };
});

it('finds nothing wrong when all is well', function () {
    expect(($this->found)())->toBe([]);
});

it('finds failed jobs for a day, and keeps when they began', function () {
    ($this->jobFails)();
    expect(($this->found)())->toBe(['1 background job failed in the last 24 hours.']);

    $this->travel(5)->minutes();
    ($this->jobFails)();
    expect(($this->found)())->toBe(['2 background jobs failed in the last 24 hours.'])
        ->and(app(SystemProblems::class)->open()[0]['started_at']->diffInMinutes(now()))->toEqual(5);

    $this->travel(25)->hours();
    expect(($this->found)())->toBe([])
        ->and(DB::table('platform_alerts')->value('over_at'))->not->toBeNull();

    ($this->jobFails)();
    expect(($this->found)())->toHaveCount(1)
        ->and(app(SystemProblems::class)->open()[0]['started_at']->equalTo(now()->startOfSecond()))->toBeTrue()
        ->and(DB::table('platform_alerts')->count())->toBe(1);
});

it('finds jobs that wait too long', function () {
    config(['queue.default' => 'database']);
    dispatch(fn () => null);
    $this->travel(4)->minutes();
    expect(($this->found)())->toBe([]);

    $this->travel(3)->minutes();
    expect(($this->found)())->toBe(['Background jobs have waited for 7 minutes.']);
});

it('says when the queue can\'t be reached', function () {
    app()->instance('queue', new class implements Factory
    {
        public function connection($name = null)
        {
            throw new RuntimeException('Connection refused');
        }
    });
    Queue::clearResolvedInstances();

    expect(($this->found)())->toBe(['The queue of background jobs can\'t be reached.']);
});

it('finds scheduled jobs that failed or are late, but not itself', function () {
    ($this->ran)('platform-billing:run', ['failed_at' => now()]);
    ($this->ran)('expenses:record-repeating', ['succeeded_at' => now()->subHours(3)]);
    ($this->ran)('health:check', ['succeeded_at' => now()->subHours(3)]);

    expect(($this->found)())->toEqualCanonicalizing(['The scheduled job platform-billing:run failed.', 'The scheduled job expenses:record-repeating is late.']);
});

it('finds SMS that don\'t go out, for the last hour only', function () {
    foreach (range(1, 4) as $time) {
        SmsCounts::failed();
    }
    expect(($this->found)())->toBe([]);

    SmsCounts::failed();
    expect(($this->found)())->toBe(['SMS aren\'t going out: 5 failed in the last hour.']);

    foreach (range(1, 5) as $time) {
        SmsCounts::sent();
    }
    expect(($this->found)())->toBe([]);

    SmsCounts::failed();
    expect(($this->found)())->toHaveCount(1);
    $this->travel(61)->minutes();
    expect(($this->found)())->toBe([]);

    $this->travel(2)->days();
    ($this->found)();
    expect(DB::table('sms_recent_counts')->count())->toBe(0);
});

it('shows both kinds of admin what is wrong on every page, naming nobody', function (PlatformRole $role) {
    ($this->jobFails)();
    ($this->found)();
    $this->travel(5)->minutes();
    actingAsPlatformAdminInPanel($role);

    $this->get('/admin')->assertOk()->assertSee('1 background job failed in the last 24 hours. Since 10 Dec, 10:30.');
    $this->get(Health::getUrl())->assertSee('fi-problems-bar', escape: false)->assertDontSee('Hana Girma');
})->with([PlatformRole::Full, PlatformRole::Support]);

it('says in the bar when the checks have stopped', function () {
    ($this->ran)('health:check', ['succeeded_at' => now()]);
    actingAsPlatformAdminInPanel();
    $this->get('/admin')->assertDontSee('fi-problems-bar', escape: false);

    $this->travel(16)->minutes();
    $this->get('/admin')->assertSee('nothing has checked the system since 10 Dec, 10:30');
});

it('shows nothing on the sign-in page', function () {
    ($this->jobFails)();
    ($this->found)();

    $this->get('/admin/login')->assertOk()->assertDontSee('background job');
});

it('takes the problem away once an admin removed the failed jobs', function () {
    ($this->jobFails)();
    ($this->found)();
    actingAsPlatformAdminInPanel();

    Livewire::test(FailedJobs::class)
        ->callAction(TestAction::make('remove')->table(app(JobsThatFailed::class)->kinds()[0]['__key']));

    expect(app(SystemProblems::class)->open())->toBe([]);
});

it('tells a service outside only whether all is well', function () {
    $this->get('/health')->assertStatus(503)->assertSee('not ok');

    ($this->ran)('health:check', ['succeeded_at' => now()]);
    $this->get('/health')->assertOk()->assertContent('ok')->assertCookieMissing(config('session.cookie'));

    ($this->jobFails)();
    ($this->found)();
    $this->get('/health')->assertStatus(503)->assertContent('not ok');

    DB::table('failed_jobs')->delete();
    ($this->found)();
    $this->get('/health')->assertOk();

    $this->travel(16)->minutes();
    $this->get('/health')->assertStatus(503);
});
