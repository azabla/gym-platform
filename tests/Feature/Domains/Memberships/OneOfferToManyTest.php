<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Notifications\PromoCodeGiven;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->today = CarbonImmutable::parse('2026-12-01');
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
});

it('gives each member their own code under the offer\'s name, and tells each', function () {
    $members = Member::factory()->count(3)->for($this->main, 'homeBranch')->create();

    $result = PromoCode::giveToEach($members, 'Win back December', '20%', $this->owner, $this->today, note: 'Lapsed in November');

    expect($result['given'])->toHaveCount(3)
        ->and($result['skipped'])->toBe(0)
        ->and(PromoCode::query()->where('offer', 'Win back December')->pluck('member_id')->sort()->values()->all())->toBe($members->pluck('id')->sort()->values()->all())
        ->and(PromoCode::query()->distinct()->count('code'))->toBe(3)
        ->and(PromoCode::query()->where('note', 'Lapsed in November')->where('max_uses', 1)->count())->toBe(3);

    Notification::assertSentTo($members, PromoCodeGiven::class);
});

it('skips members being erased or archived, and those outside a manager\'s branches', function () {
    $atMain = Member::factory()->for($this->main, 'homeBranch')->create();
    $atBole = Member::factory()->for($this->bole, 'homeBranch')->create();
    $archived = Member::factory()->for($this->main, 'homeBranch')->create();
    $archived->delete();
    $beingErased = Member::factory()->for($this->main, 'homeBranch')->create(['erase_requested_at' => CarbonImmutable::now(), 'erase_on' => '2026-12-31']);
    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $manager->assignToBranches($this->main);

    $result = PromoCode::giveToEach([$atMain, $atBole, $archived, $beingErased], 'Win back', '500', $manager, $this->today);

    expect(array_map(fn (PromoCode $code): ?int => $code->member_id, $result['given']))->toBe([$atMain->id])
        ->and($result['skipped'])->toBe(3);
});

it('refuses more than 500 members at once', function () {
    $members = array_fill(0, 501, Member::factory()->for($this->main, 'homeBranch')->make());

    PromoCode::giveToEach($members, 'Too many', '10%', $this->owner, $this->today);
})->throws(InvalidArgumentException::class);
