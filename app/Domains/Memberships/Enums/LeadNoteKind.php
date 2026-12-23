<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Enums;

/**
 * An entry in a lead's history (ADR 0075): a call, a text, a visit or a
 * note staff logged, or what happened to the lead: signed up online,
 * started a trial, joined, was lost or reopened.
 */
enum LeadNoteKind: string
{
    case Call = 'call';
    case Sms = 'sms';
    case Visit = 'visit';
    case Note = 'note';
    case SignedUp = 'signed_up';
    case Trial = 'trial';
    case Joined = 'joined';
    case Lost = 'lost';
    case Reopened = 'reopened';

    public function label(): string
    {
        return match ($this) {
            self::Call => 'Call',
            self::Sms => 'Text message',
            self::Visit => 'Visit',
            self::Note => 'Note',
            self::SignedUp => 'Signed up online',
            self::Trial => 'Trial started',
            self::Joined => 'Joined',
            self::Lost => 'Lost',
            self::Reopened => 'Reopened',
        };
    }

    /**
     * What staff log by hand.
     *
     * @return list<self>
     */
    public static function logged(): array
    {
        return [self::Call, self::Visit, self::Note];
    }
}
