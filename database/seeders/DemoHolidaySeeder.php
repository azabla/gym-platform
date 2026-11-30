<?php

namespace Database\Seeders;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\AnnouncedHoliday;
use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\EthiopianCalendar\Holiday;
use App\Domains\Shared\EthiopianCalendar\PublicHoliday;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Holidays at Demo Gym (ADR 0051): both branches closed for the next Timket,
 * as Add holidays on Closures would close them. Run it after the base seed,
 * as `make demo` does; it adds nothing the second time.
 */
class DemoHolidaySeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        $currentOrganization->run($gym, function () use ($gym): bool {
            $today = $gym->today();
            $timket = collect(AnnouncedHoliday::holidaysBetween($today->addDay(), $today->addYear()))
                ->first(fn (Holiday $holiday): bool => $holiday->holiday === PublicHoliday::Timket);

            if ($timket === null || BranchClosure::query()->where('starts_on', $timket->date)->exists()) {
                $this->command?->info('The demo holiday closure is already there.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $day = CarbonImmutable::parse($timket->date);
            BranchClosure::schedule($owner, $gym->branches()->orderBy('name')->get()->all(), $day, $day, __(PublicHoliday::Timket->label(), [], $gym->messageLanguage()->value));

            $this->command?->info("Closed Demo Gym's branches for Timket on {$timket->date}.");

            return true;
        });
    }
}
