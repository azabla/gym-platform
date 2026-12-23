<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Enums;

/**
 * Where a lead heard of the gym or reached it (ADR 0075). The online form
 * is the gym's public sign-up page; staff pick the others.
 */
enum LeadSource: string
{
    case Desk = 'desk';
    case PhoneCall = 'phone_call';
    case OnlineForm = 'online_form';
    case SocialMedia = 'social_media';
    case Referral = 'referral';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Desk => 'At the desk',
            self::PhoneCall => 'Phone call',
            self::OnlineForm => 'Online sign-up',
            self::SocialMedia => 'Social media',
            self::Referral => 'Referred by someone',
            self::Other => 'Other',
        };
    }

    /**
     * The sources staff choose from; the online form sets its own.
     *
     * @return list<self>
     */
    public static function forStaff(): array
    {
        return [self::Desk, self::PhoneCall, self::SocialMedia, self::Referral, self::Other];
    }
}
