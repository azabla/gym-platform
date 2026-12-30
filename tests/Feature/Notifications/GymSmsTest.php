<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Identity\Notifications\SignInCodeNotification;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Notifications\Sms\Exceptions\SmsNotSent;
use App\Domains\Notifications\Sms\GymSmsCounts;
use App\Domains\Notifications\Sms\SmsParts;
use App\Domains\Notifications\Sms\SmsSender;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Notifications\GymSmsAllowance;
use App\Notifications\LeadText;
use App\Notifications\MemberErasureScheduled;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * The SMS each gym causes, counted by month (ADR 0084).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:30', 'Africa/Addis_Ababa'));
    $this->texts = new class implements SmsSender
    {
        /** @var list<string> */
        public array $sent = [];

        public bool $fails = false;

        public function send(PhoneNumber $to, string $message): void
        {
            if ($this->fails) {
                throw new SmsNotSent('No credit.');
            }

            $this->sent[] = $message;
        }
    };
    app()->instance(SmsSender::class, $this->texts);
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->lead = Lead::factory()->for($this->gym)->create();
    $this->countOf = fn (Organization $gym): array => GymSmsCounts::of([$gym->id => GymSmsAllowance::monthOf($gym)])[$gym->id];
});

it('knows how many SMS a text goes out as', function (string $text, int $parts) {
    expect(SmsParts::of($text))->toBe($parts);
})->with([
    'empty' => ['', 1],
    '160 plain' => [str_repeat('a', 160), 1],
    '161 plain' => [str_repeat('a', 161), 2],
    '306 plain' => [str_repeat('a', 306), 2],
    '307 plain' => [str_repeat('a', 307), 3],
    'brackets take two' => [str_repeat('[', 81), 2],
    '70 Amharic' => [str_repeat('ሰ', 70), 1],
    '71 Amharic' => [str_repeat('ሰ', 71), 2],
    '134 Amharic' => [str_repeat('ሰ', 134), 2],
    '135 Amharic' => [str_repeat('ሰ', 135), 3],
    'one Amharic letter in English' => [str_repeat('a', 70).'ሰ', 2],
    'emoji take two' => [str_repeat('😀', 36), 2],
]);

it('counts what each gym sends, in parts, and never mixes gyms', function () {
    $other = Lead::factory()->create();
    $this->lead->notify(LeadText::to($this->lead, 'Hello.'));
    $this->lead->notify(LeadText::to($this->lead, str_repeat('ሰላም ', 50)));
    $other->notify(LeadText::to($other, 'Hello.'));

    expect($this->texts->sent)->toHaveCount(3)
        ->and(($this->countOf)($this->gym))->toBe(['sent' => 1 + SmsParts::of($this->texts->sent[1]), 'held' => 0])
        ->and(($this->countOf)($other->organization))->toBe(['sent' => 1, 'held' => 0]);
});

it('counts texts to members, and not a text that failed', function () {
    $member = Member::factory()->for(Branch::factory()->for($this->gym), 'homeBranch')->create();
    $member->notifyNow(MemberErasureScheduled::for($member, $this->gym));
    $sent = ($this->countOf)($this->gym)['sent'];

    $this->texts->fails = true;
    expect(fn () => $this->lead->notifyNow(LeadText::to($this->lead, 'Hello.')))->toThrow(SmsNotSent::class)
        ->and($sent)->toBeGreaterThan(0)
        ->and(($this->countOf)($this->gym)['sent'])->toBe($sent);
});

it('doesn\'t count sign-in codes on any gym', function () {
    Notification::route('sms', '+251911223344')->notifyNow(new SignInCodeNotification('123456'));
    User::factory()->withPhone('0911 22 33 44')->create()->notifyNow(new SignInCodeNotification('123456'));

    expect($this->texts->sent)->toHaveCount(2)
        ->and(DB::table('gym_sms_counts')->count())->toBe(0);
});

it('starts a new count at midnight on the 1st where the gym is', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 23:59', 'Africa/Addis_Ababa'));
    $this->lead->notify(LeadText::to($this->lead, 'Hello.'));
    $this->travelTo(CarbonImmutable::parse('2027-01-01 00:01', 'Africa/Addis_Ababa'));
    expect(($this->countOf)($this->gym)['sent'])->toBe(0);

    $this->lead->notify(LeadText::to($this->lead, 'Hello.'));
    expect(DB::table('gym_sms_counts')->orderBy('month')->pluck('sent', 'month')->all())->toBe(['2026-12-01' => 1, '2027-01-01' => 1]);
});
