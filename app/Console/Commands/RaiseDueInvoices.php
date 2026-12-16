<?php

namespace App\Console\Commands;

use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class RaiseDueInvoices extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'invoices:raise-due';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Raise the invoices of repeating invoices whose time has come';

    /**
     * Execute the console command. It runs hourly over the gyms that aren't
     * paused, raising each run once (ADR 0072).
     */
    public function handle(CurrentOrganization $currentOrganization): int
    {
        $raised = 0;

        Organization::query()->active()->orderBy('id')->each(function (Organization $gym) use ($currentOrganization, &$raised): void {
            $raised += $currentOrganization->run($gym, fn (): int => RepeatingInvoice::raiseDue($gym));
        });

        $this->info("Raised {$raised} ".Str::plural('invoice', $raised).'.');

        return self::SUCCESS;
    }
}
