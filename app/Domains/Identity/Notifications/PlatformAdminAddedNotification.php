<?php

declare(strict_types=1);

namespace App\Domains\Identity\Notifications;

use App\Domains\Identity\Models\User;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Shared\Language\Language;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells someone they were made a platform admin, by SMS from the queue, in
 * their message language: with a link to set their password when they have
 * none yet, otherwise where to sign in. See ADR 0083.
 */
class PlatformAdminAddedNotification extends Notification implements SendableBySms, ShouldQueue
{
    use Queueable;

    /**
     * How many times the queue tries to send it.
     */
    public int $tries = 3;

    public function __construct(public readonly ?string $token) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return list<class-string>
     */
    public function via(object $notifiable): array
    {
        return [SmsChannel::class];
    }

    public function toSms(object $notifiable): string
    {
        return (string) __($this->token === null ? 'sms.platform_admin_added' : 'sms.platform_admin_invite', [
            'app' => (string) config('app.name'),
            'url' => $this->token === null ? route('filament.admin.auth.login') : route('staff.password.edit', ['token' => $this->token]),
        ], $notifiable instanceof User ? $notifiable->messageLanguage()->value : Language::English->value);
    }
}
