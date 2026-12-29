<?php

namespace App\Console\Commands;

use App\Dashboards\SystemProblems;
use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Identity\Models\User;
use App\Domains\Notifications\Sms\SmsCounts;
use App\Notifications\SystemProblemsText;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class CheckHealth extends Command
{
    /** Admins are texted from this hour in Addis Ababa ... */
    private const TEXTS_FROM_HOUR = 7;

    /** ... and until this one; what still lasts is texted in the morning. */
    private const TEXTS_UNTIL_HOUR = 21;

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

        $this->tellAdmins($problems);

        foreach ($problems->open() as $open) {
            $this->warn($open['problem']->text());
        }

        $this->info('Checked.');

        return self::SUCCESS;
    }

    /**
     * Text the full admins who want it, at once and not through the queue,
     * which may be what is wrong. When none of the texts goes out, the next
     * check tries again.
     */
    private function tellAdmins(SystemProblems $problems): void
    {
        $hour = CarbonImmutable::now(SmsCounts::TIMEZONE)->hour;
        $toText = $problems->toText();

        if ($toText === [] || $hour < self::TEXTS_FROM_HOUR || $hour >= self::TEXTS_UNTIL_HOUR) {
            return;
        }

        $told = User::query()
            ->where('is_platform_admin', true)
            ->where('platform_role', PlatformRole::Full)
            ->where('gets_alert_texts', true)
            ->whereNotNull('phone')
            ->get()
            ->filter(fn (User $admin): bool => rescue(function () use ($admin, $toText): bool {
                Notification::sendNow($admin, new SystemProblemsText($toText));

                return true;
            }, false));

        if ($told->isNotEmpty()) {
            $problems->texted($toText);
        }
    }
}
