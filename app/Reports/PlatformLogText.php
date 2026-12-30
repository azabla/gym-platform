<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\Models\PlatformActivity;
use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Shared\Dates\ReadableDate;
use App\Domains\Shared\EthiopianCalendar\PublicHoliday;
use Carbon\CarbonImmutable;

/**
 * What a line of the admin log says (ADR 0083), in English as the rest of
 * the admin panel. Lines keep what they showed when written.
 */
final class PlatformLogText
{
    /** What each detail that may have changed is called. */
    private const NAMES = [
        'name' => 'name',
        'timezone' => 'time zone',
        'message_language' => 'message language',
        'plan' => 'plan',
        'monthly_price' => 'monthly price',
        'extra_branch_price' => 'each extra branch',
        'months_per_invoice' => 'months an invoice',
        'grace_days' => 'days before a pause',
        'tin' => 'TIN',
        'address' => 'address',
        'phone' => 'phone',
        'pay_to' => 'accounts to pay into',
        'discount_3_months' => 'discount for 3 months',
        'discount_6_months' => 'discount for 6 months',
        'discount_12_months' => 'discount for 12 months',
        'most_members' => 'most members',
        'most_branches' => 'most branches',
        'most_staff' => 'most staff',
        'most_sms' => 'most SMS a month',
    ];

    public static function of(PlatformActivity $line): string
    {
        $details = $line->details;
        $text = fn (string $key): string => isset($details[$key]) ? (string) $details[$key] : '';
        $date = fn (string $key): string => $text($key) === '' ? '' : ReadableDate::short(CarbonImmutable::parse($text($key)), 'en');
        $holiday = fn (string $key): string => PublicHoliday::tryFrom($text($key))?->label() ?? $text($key);
        $role = fn (string $key): string => PlatformRole::tryFrom($text($key))?->label() ?? 'no kind';

        return match ($line->action) {
            PlatformAction::GymOpened => $text('name').', at /staff/'.$text('slug'),
            PlatformAction::GymEdited, PlatformAction::BillingChanged, PlatformAction::PlatformDetailsChanged => self::changes($details),
            PlatformAction::GymPaused, PlatformAction::GymClosed, PlatformAction::SupportVisitStarted => $text('reason'),
            PlatformAction::GymResumed, PlatformAction::GymReopened => $text('note'),
            PlatformAction::OwnerInvited => '',
            PlatformAction::BillingSetUp => self::joined([
                $text('plan').' at '.$text('monthly_price').' a month',
                $text('trial_ends_on') === '' ? '' : 'free until '.$date('trial_ends_on'),
                'billed from '.$date('first_billing_day'),
            ]),
            PlatformAction::TrialExtended => 'Until '.$date('until').' (was '.$date('until_was').')',
            PlatformAction::PlanRequestAccepted => self::joined([$text('plan'), self::changes(array_diff_key($details, ['plan' => true]))]),
            PlatformAction::PlanRequestDeclined => $text('plan').': '.$text('reason'),
            PlatformAction::ExtraGiven => self::joined([
                self::extra($details),
                $text('ends_on') === '' ? 'no end' : 'until '.$date('ends_on'),
                $text('monthly_price') === '' ? 'free' : $text('monthly_price').' a month',
                $text('reason'),
            ]),
            PlatformAction::ExtraExtended => self::extra($details).': '.($text('ends_on') === '' ? 'no end' : 'until '.$date('ends_on')).' (was '.$date('ends_on_was').')',
            PlatformAction::ExtraEnded => self::extra($details).': last day '.$date('ends_on').' (was '.($text('ends_on_was') === '' ? 'no end' : $date('ends_on_was')).') · '.$text('reason'),
            PlatformAction::InvoicePaymentRecorded => self::joined([
                $text('invoice').': '.$text('amount').' by '.$text('method').($text('reference') === '' ? '' : ' '.$text('reference')),
                'paid on '.$date('paid_on'),
            ]),
            PlatformAction::InvoiceVoided => $text('invoice').' of '.$text('total').': '.$text('reason'),
            PlatformAction::InvoiceGivenTime => $text('invoice').': until '.$date('until').' (was '.$date('until_was').')',
            PlatformAction::PlanAdded => $text('plan').' at '.$text('monthly_price').' a month',
            PlatformAction::PlanEdited => self::joined([
                $text('plan'),
                self::changes(array_diff_key($details, ['plan' => true])),
                $text('added') === '' ? '' : 'added '.$text('added'),
                $text('taken_away') === '' ? '' : 'took away '.$text('taken_away'),
            ]),
            PlatformAction::PlanRetired, PlatformAction::PlanOfferedAgain => $text('plan'),
            PlatformAction::HolidayAdded, PlatformAction::HolidayRemoved => $holiday('holiday').' on '.$date('date'),
            PlatformAction::HolidayCorrected => $holiday('holiday').' on '.$date('date')
                .' (was '.($text('holiday_was') === '' ? '' : $holiday('holiday_was').' on ').($text('date_was') === '' ? $date('date') : $date('date_was')).')',
            PlatformAction::AdminAdded => $text('name').', '.lcfirst($role('role')),
            PlatformAction::AdminRoleChanged => $text('name').': '.lcfirst($role('role')).' (was '.lcfirst($role('role_was')).')',
            PlatformAction::AdminRemoved, PlatformAction::AdminAuthenticatorReset => $text('name'),
            PlatformAction::FailedJobsTriedAgain, PlatformAction::FailedJobsRemoved => $text('job').', '.$text('error').': '.$text('times'),
        };
    }

    /**
     * "Group classes", or "Members: 50 more".
     *
     * @param  array<string, scalar|null>  $details
     */
    private static function extra(array $details): string
    {
        $limit = Limit::tryFrom((string) ($details['limit'] ?? ''));

        return $limit === null
            ? (string) Feature::tryFrom((string) ($details['feature'] ?? ''))?->label()
            : $limit->shortLabel().': '.($details['how_many'] ?? '').' more';
    }

    /**
     * Who did it: an admin, or a command on the server.
     */
    public static function by(PlatformActivity $line): string
    {
        return $line->admin === null ? 'Server command' : $line->admin->name;
    }

    /**
     * "name: Demo Gym Bole (was Demo Gym) · TIN: 0012345678 (was none)", in
     * the order of NAMES.
     *
     * @param  array<string, scalar|null>  $details
     */
    private static function changes(array $details): string
    {
        $changes = [];

        foreach (self::NAMES as $key => $name) {
            if (array_key_exists($key.'_was', $details)) {
                $changes[] = $name.': '.self::orNone($details[$key] ?? null).' (was '.self::orNone($details[$key.'_was']).')';
            }
        }

        return implode(' · ', $changes);
    }

    private static function orNone(string|int|float|bool|null $value): string
    {
        return $value === null ? 'none' : (string) $value;
    }

    /**
     * @param  list<string>  $parts
     */
    private static function joined(array $parts): string
    {
        return implode(' · ', array_filter($parts, fn (string $part): bool => $part !== ''));
    }
}
