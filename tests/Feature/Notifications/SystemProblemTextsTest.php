<?php

declare(strict_types=1);

use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Identity\Models\User;
use App\Domains\Notifications\Sms\Exceptions\SmsNotSent;
use App\Domains\Notifications\Sms\SmsSender;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Filament\Admin\Auth\EditProfile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Texts to full platform admins when something is wrong with the system
 * (ADR 0084).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:30', 'Africa/Addis_Ababa'));
    $this->texts = new class implements SmsSender
    {
        /** @var list<array{string, string}> */
        public array $sent = [];

        /** @var list<string> */
        public array $fails = [];

        public function send(PhoneNumber $to, string $message): void
        {
            if (in_array($to->e164, $this->fails, true)) {
                throw new SmsNotSent('No credit.');
            }

            $this->sent[] = [$to->e164, $message];
        }
    };
    app()->instance(SmsSender::class, $this->texts);
    $this->admin = User::factory()->withPhone('0911 00 00 01')->create();
    $this->admin->makePlatformAdmin();
    $this->jobFails = fn () => DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'payload' => '{"displayName":"X"}', 'exception' => 'RuntimeException: Not sent to Hana.', 'failed_at' => now(),
    ]);
    $this->check = function (): int {
        $before = count($this->texts->sent);
        $this->artisan('health:check')->assertSuccessful();

        return count($this->texts->sent) - $before;
    };
});

it('texts once when a problem begins, and once a day while it lasts, without the queue', function () {
    config(['queue.default' => 'database']);
    ($this->jobFails)();

    expect(($this->check)())->toBe(1)
        ->and($this->texts->sent[0])->toBe(['+251911000001', config('app.name').': 1 background job failed in the last 24 hours. See '.route('filament.admin.pages.health')])
        ->and(($this->check)())->toBe(0);

    $this->travel(23)->hours();
    ($this->jobFails)();
    expect(($this->check)())->toBe(0);
    $this->travel(1)->hours();
    expect(($this->check)())->toBe(1);
});

it('puts several problems in one text', function () {
    ($this->jobFails)();
    DB::table('scheduled_runs')->insert(['command' => 'platform-billing:run', 'failed_at' => now(), 'created_at' => now()]);
    DB::table('scheduled_runs')->insert(['command' => 'invoices:raise-due', 'failed_at' => now(), 'created_at' => now()]);

    expect(($this->check)())->toBe(1)
        ->and($this->texts->sent[0][1])->toContain('1 background job failed in the last 24 hours. And 2 more.');
});

it('doesn\'t text the same problem again when it is back within an hour', function () {
    ($this->jobFails)();
    ($this->check)();
    DB::table('failed_jobs')->delete();
    $this->travel(10)->minutes();
    ($this->check)();
    ($this->jobFails)();
    $this->travel(10)->minutes();
    expect(($this->check)())->toBe(0);

    $this->travel(45)->minutes();
    expect(($this->check)())->toBe(1);
});

it('waits for the morning', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 21:00', 'Africa/Addis_Ababa'));
    ($this->jobFails)();
    expect(($this->check)())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-12-11 06:55', 'Africa/Addis_Ababa'));
    expect(($this->check)())->toBe(0);

    $this->travel(5)->minutes();
    expect(($this->check)())->toBe(1);
});

it('texts only full admins who want it, in their language', function () {
    $this->admin->forceFill(['message_language' => 'am'])->save();
    User::factory()->withPhone('0911 00 00 02')->create()->makePlatformAdmin(role: PlatformRole::Support);
    User::factory()->withPhone('0911 00 00 03')->create();
    $quiet = User::factory()->withPhone('0911 00 00 04')->create();
    $quiet->makePlatformAdmin();
    $quiet->forceFill(['gets_alert_texts' => false])->save();
    ($this->jobFails)();

    expect(($this->check)())->toBe(1)
        ->and($this->texts->sent[0][0])->toBe('+251911000001')
        ->and($this->texts->sent[0][1])->toContain('አልተሳካም');
});

it('tries again when no text went out, and not when one did', function () {
    $this->texts->fails = ['+251911000001'];
    ($this->jobFails)();
    expect(($this->check)())->toBe(0);

    User::factory()->withPhone('0911 00 00 05')->create()->makePlatformAdmin();
    expect(($this->check)())->toBe(1);

    $this->texts->fails = [];
    expect(($this->check)())->toBe(0);
});

it('lets a full admin turn the texts off on their profile, and a support admin not see it', function () {
    $admin = actingAsPlatformAdminInPanel();
    Livewire::test(EditProfile::class)
        ->assertFormSet(['gets_alert_texts' => true])
        ->fillForm(['gets_alert_texts' => false])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($admin->refresh()->gets_alert_texts)->toBeFalse();

    actingAsPlatformAdminInPanel(PlatformRole::Support);
    Livewire::test(EditProfile::class)->assertFormFieldHidden('gets_alert_texts');
});
