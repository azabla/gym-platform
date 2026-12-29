<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Dashboards\SystemProblem;
use App\Domains\Identity\Models\User;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;
use Illuminate\Notifications\Notification;

/**
 * Tells a full platform admin that something is wrong with the system (ADR
 * 0084): the first problem, how many more there are, and where to look. It
 * isn't queued, as the queue may be what is wrong.
 */
final class SystemProblemsText extends Notification implements SendableBySms
{
    /**
     * @param  non-empty-list<SystemProblem>  $problems
     */
    public function __construct(private readonly array $problems) {}

    /**
     * @return list<class-string>
     */
    public function via(object $notifiable): array
    {
        return [SmsChannel::class];
    }

    public function toSms(object $notifiable): string
    {
        $language = $notifiable instanceof User ? $notifiable->messageLanguage()->value : 'en';
        $more = count($this->problems) - 1;

        return (string) __($more === 0 ? 'sms.problem' : 'sms.problem_and_more', [
            'app' => (string) config('app.name'),
            'problem' => $this->problems[0]->text($language),
            'more' => $more,
            'url' => route('filament.admin.pages.health'),
        ], $language);
    }
}
