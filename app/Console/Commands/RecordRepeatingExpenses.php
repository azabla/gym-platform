<?php

namespace App\Console\Commands;

use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class RecordRepeatingExpenses extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'expenses:record-repeating';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Record the monthly expenses due today, such as rent and salaries';

    /**
     * Run every hour; from 06:00 where each gym is, its repeating expenses
     * due today are recorded, and any missed in the last 2 months, each once.
     * See ADR 0047.
     */
    public function handle(CurrentOrganization $currentOrganization): int
    {
        $recorded = 0;

        foreach (Organization::query()->active()->orderBy('id')->get() as $gym) {
            $recorded += (int) $currentOrganization->run($gym, fn (): int => RepeatingExpense::recordDue($gym));
        }

        $this->info("Recorded {$recorded} repeating ".Str::plural('expense', $recorded).'.');

        return self::SUCCESS;
    }
}
