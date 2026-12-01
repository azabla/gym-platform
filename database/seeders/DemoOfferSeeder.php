<?php

namespace Database\Seeders;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Reports\LapsedMembersReport;
use Illuminate\Database\Seeder;

/**
 * One offer to many members at Demo Gym (ADR 0062): the owner gives every
 * member to win back (their membership ended, nothing since) 25% off as
 * "Win back", each their own code. Run it after DemoActivitySeeder, as
 * `make demo` does; it adds nothing the second time.
 */
class DemoOfferSeeder extends Seeder
{
    public const OFFER = 'Win back';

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

            return true;
        });
    }
}
