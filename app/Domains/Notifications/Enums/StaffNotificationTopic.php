<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Enums;

/**
 * What a message to staff is about (ADR 0027). Each staff member chooses, at
 * each gym, whether each topic also comes by push (on until turned off) and
 * by SMS (off until turned on); the inbox gets every message. See ADR 0035.
 * The platform's bill to the gym goes to its owners by every way, and isn't
 * theirs to choose (ADR 0045), and so does the platform's support opening
 * the gym's panel (ADR 0048). Offers tells staff an offer they scheduled
 * was given (ADR 0064), Leads who signed up online (ADR 0075), Shifts that
 * their own were changed or that someone is late (ADR 0079), and Pay that
 * they were paid, or that staff pay waits for an owner (ADR 0080).
 */
enum StaffNotificationTopic: string
{
    case OnlinePayments = 'online_payments';
    case Refunds = 'refunds';
    case AppFreezes = 'app_freezes';
    case MembersToCall = 'members_to_call';
    case PlatformBill = 'platform_bill';
    case PlatformSupport = 'platform_support';
    case TurnedAway = 'turned_away';
    case Training = 'training';
    case Classes = 'classes';
    case Offers = 'offers';
    case Cash = 'cash';
    case Leads = 'leads';
    case Shifts = 'shifts';
    case Pay = 'pay';

    /**
     * The topics staff choose push and SMS for.
     *
     * @return list<self>
     */
    public static function chosenByStaff(): array
    {
        return [self::OnlinePayments, self::Refunds, self::AppFreezes, self::MembersToCall, self::TurnedAway, self::Training, self::Classes, self::Offers, self::Cash, self::Leads, self::Shifts, self::Pay];
    }
}
