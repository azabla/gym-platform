<?php

namespace Database\Seeders;

use App\Audiences\AudienceMembers;
use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Models\Audience;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Repeats\Repetition;
use App\Reports\LapsedMembersReport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * One offer to many members at Demo Gym (ADR 0062): the owner gives every
 * member to win back (their membership ended, nothing since) 25% off as
 * "Win back", each their own code. It also schedules a "New Year" offer,
 * 20% off, for next Monday at 09:00, for five members who aren't lapsed
 * (ADR 0064), and saves the audience "To win back at Main" with a "Come
 * back" offer for it next Monday at 10:00 (ADR 0065), repeating on the 1st
 * of each month (ADR 0066). Run it after
 * DemoActivitySeeder, as `make demo` does; it adds
 * nothing the second time.
 */
class DemoOfferSeeder extends Seeder
{
    public const OFFER = 'Win back';

    public const SCHEDULED_OFFER = 'New Year';

    public const AUDIENCE = 'To win back at Main';

    public const AUDIENCE_OFFER = 'Come back';

    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        $currentOrganization->run($gym, function () use ($gym): bool {
            if (PromoCode::query()->withTrashed()->where('offer', self::OFFER)->exists()) {
                $this->command?->info('Demo Gym has given its win-back offer already.');

                return false;
            }

            $lapsed = Member::query()->whereKey(array_keys(LapsedMembersReport::lapsed(null, $gym->today())))->orderBy('id')->limit(PromoCode::MOST_MEMBERS_AT_ONCE)->get();

            if ($lapsed->isEmpty()) {
                $this->command?->warn('Demo Gym has no members to win back: run DemoActivitySeeder first.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $result = PromoCode::giveToEach($lapsed->all(), self::OFFER, '25%', $owner, $gym->today(), note: 'Their membership ended and nothing since');

            $this->command?->info(count($result['given']).' members to win back have a code of their own.');

            $active = Member::query()->whereKeyNot($lapsed->modelKeys())->orderBy('id')->limit(5)->get();
            $nextMonday = CarbonImmutable::parse($gym->today()->next('Monday')->toDateString().' 09:00', $gym->timezone);

            if ($active->isNotEmpty() && ! ScheduledOffer::query()->where('offer', self::SCHEDULED_OFFER)->exists()) {
                ScheduledOffer::schedule($owner, $active, $nextMonday, self::SCHEDULED_OFFER, '20%', $nextMonday->addDays(PromoCode::GIVEN_FOR_DAYS), note: 'Start the year with us');
                $this->command?->info("The New Year offer is scheduled for {$active->count()} members on {$nextMonday->toDateString()} at 09:00.");
            }

            $main = $gym->branches()->where('name', 'Main Branch')->first();

            if ($main !== null && ! Audience::query()->where('name', self::AUDIENCE)->exists()) {
                $audience = Audience::named($owner, self::AUDIENCE, new AudienceRules(homeBranchId: $main->id, toWinBack: true));
                $at = $nextMonday->setTime(10, 0);
                ScheduledOffer::scheduleFor($owner, $audience, AudienceMembers::of($audience, $owner)->count(), $at, self::AUDIENCE_OFFER, '30%', $at->addDays(PromoCode::GIVEN_FOR_DAYS));
                $this->command?->info("The Come back offer is scheduled for the audience To win back at Main on {$at->toDateString()} at 10:00.");
            }

            $toWinBackAtMain = Audience::query()->where('name', self::AUDIENCE)->first();

            if ($toWinBackAtMain !== null && ! RepeatingOffer::query()->exists()) {
                RepeatingOffer::start($owner, $toWinBackAtMain, new Repetition(Repetition::MONTHLY, 1, '09:00', $gym->timezone, $gym->today()->toDateString()), self::AUDIENCE_OFFER, '25%');
                $this->command?->info('Come back repeats on the 1st of each month at 09:00 to To win back at Main.');
            }

            return true;
        });
    }
}
