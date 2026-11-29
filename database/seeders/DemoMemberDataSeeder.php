<?php

namespace Database\Seeders;

use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Illuminate\Database\Seeder;

/**
 * Member data at Demo Gym (ADR 0049): the owner took a copy of Dawit
 * Tesfaye's data, and asked for a member whose membership expired and who
 * owes nothing to be erased, so the members list has one "Erasing on" to
 * find and undo. Run it after DemoActivitySeeder, as `make demo` does; it
 * adds nothing the second time.
 */
class DemoMemberDataSeeder extends Seeder
{
    /** Members whose membership expired, in the order tried. */
    private const TO_ERASE = ['Fitsum Asfaw', 'Lidya Negash', 'Surafel Kebede', 'Blen Tefera'];

    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        $currentOrganization->run($gym, function () use ($gym): bool {
            if (Member::query()->withTrashed()->whereNotNull('erase_requested_at')->exists()) {
                $this->command?->info('The demo member data is already there.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            Member::query()->where('full_name', 'Dawit Tesfaye')->first()?->logDataCopy($owner);

            foreach (self::TO_ERASE as $name) {
                $member = Member::query()->where('full_name', $name)->first();

                if ($member !== null && ! (Payment::balancesDueOf([(int) $member->getKey()])[(int) $member->getKey()] ?? null)?->isPositive()) {
                    $member->requestErasure($owner, 'Asked at the desk to be removed.');
                    $this->command?->info("Took a copy of Dawit Tesfaye's data, and asked for {$name} to be erased.");

                    return true;
                }
            }

            $this->command?->info('No demo member to erase; run DemoActivitySeeder first.');

            return false;
        });
    }
}
