<?php

namespace App\Console\Commands;

use App\Dashboards\SystemProblems;
use App\Domains\Notifications\Sms\SmsCounts;
use Illuminate\Console\Command;

class CheckHealth extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'health:check';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Look for problems with the system and tell platform admins';

    /**
     * Execute the console command. It runs every five minutes, gyms paused or
     * not, as it is about the system and not about any gym (ADR 0084).
     */
    public function handle(SystemProblems $problems): int
    {
        $problems->check();
        SmsCounts::forgetOldHours();

        foreach ($problems->open() as $open) {
            $this->warn($open['problem']->text());
        }

        $this->info('Checked.');

        return self::SUCCESS;
    }
}
