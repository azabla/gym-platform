<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\ScheduledOfferStatus;
use App\Domains\Memberships\Events\ScheduledOfferGiven;
use App\Domains\Memberships\Exceptions\ScheduledOfferRefused;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Notifications\PromoCodeGiven;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $this->saturday = CarbonImmutable::parse('2026-12-19 09:00', 'Africa/Addis_Ababa');
});

function scheduleOffer(Staff $by, iterable $members, CarbonImmutable $sendAt, string $endsOn = '2027-01-18', bool $coversPlans = true): ScheduledOffer
{
    return ScheduledOffer::schedule($by, $members, $sendAt, 'Win back December', '20%', CarbonImmutable::parse($endsOn), coversPlans: $coversPlans, note: 'Lapsed in November');
}

function refusalOf(callable $call): ?ScheduledOfferRefused
{
    try {
        $call();
    } catch (ScheduledOfferRefused $refused) {
        return $refused;
    }

    return null;
}

it('schedules an offer for the members chosen, kept in UTC', function () {
    $members = Member::factory()->count(2)->for($this->main, 'homeBranch')->create();

    $scheduled = scheduleOffer($this->owner, $members, $this->saturday);

    expect($scheduled->status())->toBe(ScheduledOfferStatus::Scheduled)
        ->and($scheduled->send_at->utc()->toDateTimeString())->toBe('2026-12-19 06:00:00')
        ->and($scheduled->givenOn()->toDateString())->toBe('2026-12-19')
        ->and($scheduled->members()->pluck('members.id')->sort()->values()->all())->toBe($members->pluck('id')->sort()->values()->all())
        ->and(PromoCode::query()->count())->toBe(0);
});

it('refuses a time gone, a last day before the day it is given, too many members and covering nothing', function () {
    $member = Member::factory()->for($this->main, 'homeBranch')->create();

    expect(refusalOf(fn () => scheduleOffer($this->owner, [$member], CarbonImmutable::now()->subMinute()))?->field)->toBe('send_at')
        ->and(refusalOf(fn () => scheduleOffer($this->owner, [$member], $this->saturday, endsOn: '2026-12-18'))?->field)->toBe('ends_on')
        ->and(refusalOf(fn () => scheduleOffer($this->owner, [$member], $this->saturday, coversPlans: false)))->toBeNull()
        ->and(refusalOf(fn () => ScheduledOffer::schedule($this->owner, [$member], $this->saturday, 'X', '20%', CarbonImmutable::parse('2027-01-01'), false, false, false))?->field)->toBe('covers_plans')
        ->and(refusalOf(fn () => ScheduledOffer::schedule($this->owner, [$member], $this->saturday, 'X', 'lots', CarbonImmutable::parse('2027-01-01')))?->field)->toBe('discount')
        ->and(refusalOf(fn () => scheduleOffer($this->owner, [], $this->saturday))?->field)->toBe('member_ids');

    $many = array_map(fn (int $id): Member => (clone $member)->forceFill(['id' => $id]), range(1, 501));
    expect(refusalOf(fn () => scheduleOffer($this->owner, $many, $this->saturday))?->field)->toBe('member_ids');
});

it('is changed or cancelled only while scheduled', function () {
    $scheduled = scheduleOffer($this->owner, Member::factory()->count(2)->for($this->main, 'homeBranch')->create(), $this->saturday);

    $scheduled->edit(['discount' => '500', 'send_at' => $this->saturday->addDay(), 'note' => null]);

    expect($scheduled->discount)->toBe('500')
        ->and($scheduled->givenOn()->toDateString())->toBe('2026-12-20')
        ->and($scheduled->note)->toBeNull()
        ->and(refusalOf(fn () => $scheduled->edit(['ends_on' => CarbonImmutable::parse('2026-12-19')]))?->field)->toBe('ends_on');

    expect($scheduled->cancel())->toBeTrue()
        ->and($scheduled->status())->toBe(ScheduledOfferStatus::Cancelled)
        ->and($scheduled->cancel())->toBeFalse()
        ->and(refusalOf(fn () => $scheduled->edit(['discount' => '10%']))?->field)->toBe('scheduled_offer');
});

it('gives each member still allowed a code from the day it goes, once', function () {
    Event::fake([ScheduledOfferGiven::class]);
    $stays = Member::factory()->for($this->main, 'homeBranch')->create();
    $archived = Member::factory()->for($this->main, 'homeBranch')->create();
    $moved = Member::factory()->for($this->main, 'homeBranch')->create();
    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $manager->assignToBranches($this->main);
    $scheduled = scheduleOffer($manager, [$stays, $archived, $moved], $this->saturday);

    $archived->delete();
    $moved->forceFill(['home_branch_id' => $this->bole->id])->save();

    expect($scheduled->give())->toBeFalse('not due yet');

    $this->travelTo($this->saturday->addMinute());

    expect($scheduled->give())->toBeTrue()
        ->and($scheduled->give())->toBeFalse()
        ->and($scheduled->status())->toBe(ScheduledOfferStatus::Given)
        ->and([$scheduled->given_count, $scheduled->skipped_count])->toBe([1, 2]);

    $code = PromoCode::query()->sole();
    expect($code->member_id)->toBe($stays->id)
        ->and($code->offer)->toBe('Win back December')
        ->and($code->note)->toBe('Lapsed in November')
        ->and($code->starts_on->toDateString())->toBe('2026-12-19')
        ->and($code->ends_on->toDateString())->toBe('2027-01-18')
        ->and($code->created_by_staff_id)->toBe($manager->id);

    Notification::assertSentTo($stays, PromoCodeGiven::class);
    Event::assertDispatchedTimes(ScheduledOfferGiven::class, 1);
});

it('is cancelled, not given, when its last day passed while the gym was paused', function () {
    $scheduled = scheduleOffer($this->owner, [Member::factory()->for($this->main, 'homeBranch')->create()], $this->saturday, endsOn: '2026-12-25');

    $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00', 'Africa/Addis_Ababa'));

    expect($scheduled->give())->toBeFalse()
        ->and($scheduled->status())->toBe(ScheduledOfferStatus::Cancelled)
        ->and(PromoCode::query()->count())->toBe(0);
});
