<?php

declare(strict_types=1);

namespace App\Filament\Admin\Support;

use App\Dashboards\SystemProblems;
use App\Domains\Notifications\Sms\SmsCounts;
use App\Filament\Admin\Pages\Health;
use Filament\Facades\Filament;
use Illuminate\Support\HtmlString;

/**
 * What is wrong with the system and since when, across the top of every
 * admin page, for both kinds of admin (ADR 0084). It goes once a check finds
 * the problem over.
 */
final class ProblemsBar
{
    /** The rest are on Health. */
    private const MOST_LINES = 5;

    public static function html(): ?HtmlString
    {
        if (! Filament::auth()->check()) {
            return null;
        }

        $problems = app(SystemProblems::class);
        $stoppedSince = $problems->checksStoppedSince();
        $at = fn ($moment): string => $moment->setTimezone(SmsCounts::TIMEZONE)->format('j M, H:i');
        $lines = array_map(fn (array $open): string => $open['problem']->text().' Since '.$at($open['started_at']).'.', $problems->open());

        if ($stoppedSince !== null) {
            array_unshift($lines, 'The scheduled jobs have stopped: nothing has checked the system since '.$at($stoppedSince).'.');
        }

        if ($lines === []) {
            return null;
        }

        $more = count($lines) - self::MOST_LINES;

        return new HtmlString(view('admin-panel.problems-bar', [
            'lines' => $more > 0 ? [...array_slice($lines, 0, self::MOST_LINES), 'And '.$more.' more.'] : $lines,
            'url' => Health::getUrl(panel: 'admin'),
        ])->render());
    }
}
