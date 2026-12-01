<?php

namespace Database\Seeders;

use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Illuminate\Database\Seeder;

/**
 * Discounts on training and class passes at Demo Gym (ADR 0058): NEWYEAR also
 * covers every training package, and the Student group also applies to
 * class passes. Run it after the demo's discounts, as `make demo` does; it
 * can run again.
 */
class DemoDiscountCoverageSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        $currentOrganization->run($gym, function (): void {
            PromoCode::query()->where('code', 'NEWYEAR')->first()?->coverTraining(Coverage::All);
            DiscountGroup::query()->where('name', 'Student')->first()?->update(['applies_to_class_passes' => true]);
        });

        $this->command?->info('NEWYEAR covers training, and the Student group class passes.');
    }
}
