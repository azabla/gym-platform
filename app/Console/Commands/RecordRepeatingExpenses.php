<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsForEachGym;
use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class RecordRepeatingExpenses extends Command
{
    use RunsForEachGym;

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
    public function handle(): int
    {
        $recorded = $this->forEachGym(Organization::query()->active()->orderBy('id')->get(), fn (Organization $gym): int => RepeatingExpense::recordDue($gym));

        $this->info("Recorded {$recorded} repeating ".Str::plural('expense', $recorded).'.');

        return $this->outcome();
    }
}
