<?php

namespace App\Notifications;

use App\Domains\Memberships\Models\Lead;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A text a staff member wrote to a lead (ADR 0075), after the gym's name so
 * they know who it is from. By SMS only: a lead has no app.
 */
final class LeadText extends Notification implements SendableBySms, ShouldQueue
{
    use HeldWhileTheGymIsPaused, Queueable;

    /** The longest text staff can write, about two SMS in English. */
    public const LONGEST = 280;

    /**
     * @param  array<string, string>  $details
     */
    private function __construct(private readonly array $details)
    {
        $this->afterCommit();
    }

    public static function to(Lead $lead, string $text): self
    {
        return new self([
            'gym' => (string) Organization::query()->findOrFail($lead->organization_id)->name,
            'text' => trim($text),
        ]);
    }

    /**
     * @return list<class-string>
     */
    public function via(object $notifiable): array
    {
        return [SmsChannel::class];
    }

    public function toSms(object $notifiable): string
    {
        return MessageText::smsTo($notifiable, 'lead_text', $this->details);
    }
}
