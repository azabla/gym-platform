<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Packages;

/**
 * A part of the system a platform plan may include or leave out (ADR 0081).
 * What isn't here every gym has: members, memberships and plans, check-ins
 * and the door, payments, cash counts, expenses, announcements, reports, the
 * member import, branches and staff.
 *
 * A new case must be added to the plans that should have it by a migration,
 * and to PackageAbilities, which says what starts something in it.
 */
enum Feature: string
{
    case Classes = 'classes';
    case Training = 'training';
    case Progress = 'progress';
    case Shifts = 'shifts';
    case StaffPay = 'staff_pay';
    case Shop = 'shop';
    case Invoices = 'invoices';
    case OnlinePayments = 'online_payments';
    case Offers = 'offers';
    case Leads = 'leads';
    case Insights = 'insights';

    public function label(): string
    {
        return match ($this) {
            self::Classes => 'Group classes',
            self::Training => 'Personal training',
            self::Progress => 'Member progress',
            self::Shifts => 'Staff shifts',
            self::StaffPay => 'Staff pay',
            self::Shop => 'Desk shop',
            self::Invoices => 'Member invoices',
            self::OnlinePayments => 'Online payments',
            self::Offers => 'Offers and discounts',
            self::Leads => 'Leads and trials',
            self::Insights => 'Insights',
        };
    }

    /**
     * What the feature is, in a line.
     */
    public function description(): string
    {
        return match ($this) {
            self::Classes => 'The timetable, booking, waiting lists and class passes.',
            self::Training => 'Training packs, sessions, trainers\' hours and what they earn.',
            self::Progress => 'Members\' measurements and goals.',
            self::Shifts => 'The rota, clocking in and hours worked.',
            self::StaffPay => 'Each month\'s pay, advances, payslips, income tax and pension.',
            self::Shop => 'Products, stock and sales at the desk.',
            self::Invoices => 'Charging members for anything else, once or every month.',
            self::OnlinePayments => 'Payment links and paying in the members app, with Chapa.',
            self::Offers => 'Promo codes, discount groups, saved audiences, offers and announcements that repeat, and refer a friend.',
            self::Leads => 'People who asked to join, free trials and the online sign-up page.',
            self::Insights => 'Charts of income, members who stay and busy hours.',
        };
    }

    /**
     * The features with these values, in the order they are listed here.
     * Values no longer known are left out.
     *
     * @param  iterable<mixed>  $values
     * @return list<self>
     */
    public static function listOf(iterable $values): array
    {
        $wanted = [];

        foreach ($values as $value) {
            $wanted[] = $value instanceof self ? $value : self::tryFrom((string) $value);
        }

        return array_values(array_filter(self::cases(), fn (self $feature): bool => in_array($feature, $wanted, true)));
    }
}
