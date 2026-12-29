<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Identity\Models\User;
use App\Domains\Notifications\Sms\GymSmsCounts;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\Events\GymExtraGiven;
use App\Domains\PlatformBilling\ExtraTerms;
use App\Domains\PlatformBilling\Models\GymExtra;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * More control for platform admins (ADR 0083): a support admin, Platform
 * Helper; two extras for Jimma Fitness on Starter, Insights free for two
 * months and room for 50 more members for 300 ETB a month; and two weeks of
 * SMS counts for the Health page; and a limit of 200 SMS a month on Starter,
 * which Jimma Fitness is near (ADR 0084). `make demo` runs it after the packages; it
 * adds nothing the second time, and messages nobody.
 */
class DemoAdminControlSeeder extends Seeder
{
    public function run(): void
    {
        $helper = User::query()->firstOrCreate(
            ['email' => 'helper@platform.test'],
            ['name' => 'Platform Helper', 'phone' => '+251911000092', 'password' => 'password'],
        );

        if (! $helper->is_platform_admin) {
            $helper->makePlatformAdmin(role: PlatformRole::Support);
        }

        $this->countSms();
        $this->limitSms();

        $gym = Organization::query()->where('slug', 'jimma-fitness')->first();
        $plan = $gym === null ? null : GymSubscription::of($gym)?->plan;

        if ($gym === null || $plan === null || in_array(Feature::Insights, $plan->features(), true) || $plan->limitOf(Limit::Members) === null) {
            $this->command?->warn('Jimma Fitness isn\'t on Starter, so it gets no extras. Run make fresh and make demo to see them.');

            return;
        }

        if (GymExtra::query()->acrossOrganizations()->where('organization_id', $gym->getKey())->exists()) {
            $this->command?->info('Jimma Fitness has its extras already.');

            return;
        }

        $admin = User::query()->where('email', 'support@platform.test')->first();

        Event::fakeFor(function () use ($gym, $admin): void {
            GymExtra::give($gym, ExtraTerms::feature(Feature::Insights, $gym->today()->addMonths(2)), 'To see its busy hours before it chooses a plan.', $admin);
            GymExtra::give($gym, ExtraTerms::more(Limit::Members, 50, monthlyPrice: Money::of('300')), 'Growing, but Standard is too much for it yet.', $admin);
        }, [GymExtraGiven::class]);

        $this->command?->info('Jimma Fitness has Insights free for two months, and 50 more members for 300 ETB a month.');
    }

    /**
     * 200 SMS a month on Starter, and Jimma Fitness near them (ADR 0084).
     */
    private function limitSms(): void
    {
        $gym = Organization::query()->where('slug', 'jimma-fitness')->first();
        $starter = PlatformPlan::query()->where('name', 'Starter')->first();

        if ($gym === null || $starter === null || $starter->limitOf(Limit::Sms) !== null) {
            return;
        }

        $starter->forceFill(['most_sms' => 200])->save();
        GymSmsCounts::take((int) $gym->getKey(), $gym->today()->startOfMonth(), 172, null);
    }

    private function countSms(): void
    {
        $today = CarbonImmutable::now('Africa/Addis_Ababa');

        if (DB::table('sms_counts')->where('day', '<=', $today->subDays(14)->toDateString())->exists()) {
            return;
        }

        DB::table('sms_counts')->insertOrIgnore(array_map(fn (int $daysAgo): array => [
            'day' => $today->subDays($daysAgo)->toDateString(),
            'sent' => 30 + ($daysAgo * 7) % 25,
            'failed' => $daysAgo % 5 === 0 ? 2 : 0,
        ], range(1, 14)));
    }
}
