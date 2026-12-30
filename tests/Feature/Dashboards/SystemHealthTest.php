<?php

declare(strict_types=1);

use App\Dashboards\JobsThatFailed;
use App\Dashboards\SystemHealth;
use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Notifications\Sms\Exceptions\SmsNotSent;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsAllowance;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Notifications\Sms\SmsCounts;
use App\Domains\Notifications\Sms\SmsSender;
use App\Filament\Admin\Widgets\FailedJobs;
use App\Filament\Admin\Widgets\HealthOverview;
use App\Filament\Admin\Widgets\ScheduledJobs;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * The system's health for platform admins (ADR 0083): jobs, SMS and scheduled
 * commands, without what any of them was about.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:30', 'Africa/Addis_Ababa'));
    $this->task = function (string $command): Event {
        foreach (app(Schedule::class)->events() as $task) {
            if (SystemHealth::nameOf($task) === $command) {
                return clone $task;
            }
        }

        throw new RuntimeException("{$command} isn't scheduled.");
    };
    $this->run = function (string $command, ?int $exitCode = 0): void {
        $task = ($this->task)($command);
        $task->exitCode = $exitCode;
        event(new ScheduledTaskFinished($task, 1.25));

        if ($exitCode !== null && $exitCode !== 0) {
            event(new ScheduledTaskFailed($task, new Exception('It failed.')));
        }
    };
    $this->stateOf = fn (string $command): string => collect(app(SystemHealth::class)->commands())->firstWhere('command', $command)['state'];
});

it('knows every scheduled command, what it does and when it runs next', function () {
    $commands = collect(app(SystemHealth::class)->commands());

    expect($commands)->toHaveCount(count(app(Schedule::class)->events()))
        ->and($commands->every(fn (array $command): bool => $command['about'] !== ''))->toBeTrue()
        ->and($commands->firstWhere('command', 'platform-billing:run')['next_at']?->toIso8601String())->toBe('2026-12-10T08:00:00+00:00')
        ->and(($this->stateOf)('platform-billing:run'))->toBe(SystemHealth::NOT_YET)
        ->and(($this->stateOf)('db:backup'))->toBe(SystemHealth::NOT_HERE);
});

it('says a command is on time, late, failed, and well again', function () {
    ($this->run)('platform-billing:run');
    expect(($this->stateOf)('platform-billing:run'))->toBe(SystemHealth::ON_TIME);

    $this->travelTo(CarbonImmutable::parse('2026-12-10 11:09', 'Africa/Addis_Ababa'));
    expect(($this->stateOf)('platform-billing:run'))->toBe(SystemHealth::ON_TIME)
        ->and(($this->stateOf)('expenses:record-repeating'))->toBe(SystemHealth::NOT_YET);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 11:11', 'Africa/Addis_Ababa'));
    expect(($this->stateOf)('platform-billing:run'))->toBe(SystemHealth::LATE)
        ->and(($this->stateOf)('expenses:record-repeating'))->toBe(SystemHealth::LATE);

    ($this->run)('platform-billing:run', null);
    expect(($this->stateOf)('platform-billing:run'))->toBe(SystemHealth::LATE);
    ($this->run)('platform-billing:run', 1);
    expect(($this->stateOf)('platform-billing:run'))->toBe(SystemHealth::FAILED);
    $this->travel(1)->minutes();
    ($this->run)('platform-billing:run');
    expect(($this->stateOf)('platform-billing:run'))->toBe(SystemHealth::ON_TIME)
        ->and(DB::table('scheduled_runs')->where('command', 'platform-billing:run')->count())->toBe(1);
});

it('watches the nightly backup where it runs', function () {
    app()->detectEnvironment(fn (): string => 'production');
    ($this->run)('db:backup');
    expect(($this->stateOf)('db:backup'))->toBe(SystemHealth::ON_TIME);

    $this->travel(1)->days();
    expect(($this->stateOf)('db:backup'))->toBe(SystemHealth::LATE);
});

it('counts SMS sent and failed by day, keeping no phone or text', function () {
    $sender = new class implements SmsSender
    {
        public bool $fails = false;

        public function send($to, string $message): void
        {
            if ($this->fails) {
                throw new SmsNotSent('No credit.');
            }
        }
    };
    $sms = new class extends Notification implements SendableBySms
    {
        public function toSms(object $notifiable): string
        {
            return 'Hello Hana';
        }
    };
    $channel = new SmsChannel($sender, app(SmsAllowance::class));
    $to = (new AnonymousNotifiable)->route('sms', '+251911223344');

    $this->travelTo(CarbonImmutable::parse('2026-12-09 23:59', 'Africa/Addis_Ababa'));
    $channel->send($to, $sms);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 00:01', 'Africa/Addis_Ababa'));
    $channel->send($to, $sms);
    $channel->send($to, $sms);
    $channel->send(new AnonymousNotifiable, $sms);
    $sender->fails = true;
    expect(fn () => $channel->send($to, $sms))->toThrow(SmsNotSent::class);

    expect(array_map(fn (array $day): array => [$day['day']->toDateString(), $day['sent'], $day['failed']], SmsCounts::ofLast(3)))
        ->toBe([['2026-12-08', 0, 0], ['2026-12-09', 1, 0], ['2026-12-10', 2, 1]]);
});

it('shows every admin the failed jobs by kind, never what they were about', function () {
    foreach (['2026-12-09 06:00', '2026-12-10 06:00', '2026-12-01 06:00'] as $failedAt) {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Notifications\\MembershipEnding', 'data' => ['command' => 'Hana Girma']]),
            'exception' => "App\\Domains\\Notifications\\Sms\\Exceptions\\SmsNotSent: No SMS to +251911223344 in /app/x.php:12\nStack trace",
            'failed_at' => $failedAt,
        ]);
    }
    ($this->run)('platform-billing:run', 1);
    actingAsPlatformAdminInPanel(PlatformRole::Support);

    expect(app(SystemHealth::class)->jobs())->toMatchArray(['failed' => 3, 'failed_last_24_hours' => 1, 'waiting' => 0, 'oldest_waiting_since' => null]);
    Livewire::test(HealthOverview::class)->assertSeeInOrder(['Failed jobs, last 24 hours', '3 kept in all', 'Nothing waits', 'See which on Health']);
    Livewire::test(FailedJobs::class)->assertSee(['MembershipEnding', 'SmsNotSent', '10 Dec 2026, 09:00'])->assertDontSee(['+251911223344', 'Hana Girma']);
    Livewire::test(ScheduledJobs::class)->assertSeeInOrder(['platform-billing:run', SystemHealth::FAILED, 'db:backup', SystemHealth::NOT_HERE]);
    $this->get('/admin/health')->assertOk()->assertSee('Health');
});

it('shows a failed job whose payload holds a null character, as queued messages do', function () {
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default',
        'payload' => json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\\Notifications\\VisitDenied', 'data' => ['command' => "O:29:\"App\\Notifications\\VisitDenied\":1:{s:10:\"\0*\0details\";a:0:{}}"]]),
        'exception' => 'RuntimeException: It failed.',
        'failed_at' => '2026-12-10 06:00',
    ]);
    actingAsPlatformAdminInPanel(PlatformRole::Support);

    expect(app(JobsThatFailed::class)->kinds())->toHaveCount(1)
        ->and(app(JobsThatFailed::class)->kinds()[0])->toMatchArray(['job' => 'VisitDenied', 'error' => 'RuntimeException', 'times' => 1]);
    Livewire::test(FailedJobs::class)->assertSee('VisitDenied');
});

it('says since when the oldest job waits', function () {
    config(['queue.default' => 'database']);
    dispatch(fn () => null);
    $this->travel(20)->minutes();

    $jobs = app(SystemHealth::class)->jobs();

    expect($jobs['waiting'])->toBe(1)
        ->and($jobs['oldest_waiting_since']?->diffInMinutes(now()))->toEqual(20);
});
