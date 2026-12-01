<?php

namespace Database\Seeders;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Illuminate\Database\Seeder;

/**
 * A promo code for one member at Demo Gym (ADR 0061): the owner gives
 * Tigist, the members app's demo member, 15% off anything, for 30 days, as
 * an apology. She is told the code in her inbox. Run it after the base seed,
 * as `make demo` does; it adds nothing the second time.
 */
class DemoMemberCodeSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        $currentOrganization->run($gym, function () use ($gym): bool {
            $tigist = Member::query()->where('phone', PhoneNumber::of('0922 34 56 78')->e164)->first();

            if ($tigist === null) {
                $this->command?->warn('Demo Gym has no Tigist: run the base seed first.');

                return false;
            }

            if (PromoCode::query()->withTrashed()->where('member_id', $tigist->id)->exists()) {
                $this->command?->info('Tigist already has a code of her own.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $code = PromoCode::giveTo($tigist, '15%', $owner, $gym->today(), note: 'Sorry the showers were out last week');

            $this->command?->info("Tigist has {$code->code}, 15% off for 30 days.");

            return true;
        });
    }
}
