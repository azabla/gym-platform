<?php

namespace App\Console\Commands;

use App\Domains\Billing\Enums\CashHandoverKind;
use App\Domains\Billing\Models\CashHandover;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class FlagUnconfirmedHandovers extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'cash-handovers:flag-unconfirmed';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Flag cash handed to someone and not confirmed within a day';

    /**
     * Execute the console command. It runs hourly over the gyms that aren't
     * paused, flagging each handover in the money log once (ADR 0070).
     */
    public function handle(CurrentOrganization $currentOrganization): int
    {
        $flagged = 0;

        Organization::query()->active()->orderBy('id')->each(function (Organization $gym) use ($currentOrganization, &$flagged): void {
            $flagged += $currentOrganization->run($gym, fn (): int => CashHandover::query()
                ->where('kind', CashHandoverKind::ToStaff)
                ->whereNull('confirmed_at')->whereNull('cancelled_at')->whereNull('flagged_unconfirmed_at')
                ->where('handed_at', '<=', CarbonImmutable::now()->subHours(CashHandover::CONFIRM_WITHIN_HOURS))
                ->get()
                ->filter(fn (CashHandover $handover): bool => $handover->flagUnconfirmed())
                ->count());
        });

        $this->info("Flagged {$flagged} ".Str::plural('handover', $flagged).'.');

        return self::SUCCESS;
    }
}
