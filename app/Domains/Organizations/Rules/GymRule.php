<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Rules;

use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Shared\Money\Exceptions\InvalidMoneyAmount;
use App\Domains\Shared\Money\Money;

/**
 * A number a gym's owners may set for the whole gym (ADR 0082), by its column
 * in gym_rules: what it is, what is allowed, and how it reads. The settings
 * page, the staff API and the log all ask here. What every gym starts with is
 * in GymRules. Most are one whole number; reminders of what ends or is due
 * are a list of days before it, or after it when negative. When the leave
 * year starts is one of a few choices. Fees are amounts, kept in minor units
 * (ADR 0087).
 */
enum GymRule: string
{
    case ClassCancelHours = 'class_cancel_hours';
    case SessionCancelHours = 'session_cancel_hours';
    case ClassReminderHours = 'class_reminder_hours';
    case SessionReminderHours = 'session_reminder_hours';
    case MembershipReminderDays = 'membership_reminder_days';
    case MembershipSmsDay = 'membership_sms_day';
    case MembershipEndedMessage = 'membership_ended_message';
    case PackReminderDays = 'pack_reminder_days';
    case PackSmsDay = 'pack_sms_day';
    case DueReminderDays = 'due_reminder_days';
    case RemindersFromHour = 'reminders_from_hour';
    case PromoCodeDays = 'promo_code_days';
    case WelcomeCodeDays = 'welcome_code_days';
    case RewardCodeDays = 'reward_code_days';
    case CheckInAgainMinutes = 'check_in_again_minutes';
    case InsideMinutes = 'inside_minutes';
    case AnnualLeaveDays = 'annual_leave_days';
    case LeaveYearStarts = 'leave_year_starts';

    case ClassLateCancelFee = 'class_late_cancel_fee';
    case ClassNoShowFee = 'class_no_show_fee';
    case SessionLateCancelFee = 'session_late_cancel_fee';
    case SessionNoShowFee = 'session_no_show_fee';

    /** The most reminders of one thing. */
    public const MOST_DAYS = 3;

    public function label(): string
    {
        return match ($this) {
            self::ClassCancelHours => 'Members cancel a class in the app until',
            self::SessionCancelHours => 'Members cancel a training session in the app until',
            self::ClassReminderHours => 'Reminder of a class',
            self::SessionReminderHours => 'Reminder of a training session',
            self::MembershipReminderDays => 'Reminders that a membership ends',
            self::MembershipSmsDay => 'The membership reminder that also goes by SMS',
            self::MembershipEndedMessage => 'Message the day after a membership ended',
            self::PackReminderDays => 'Reminders that training or a class pass ends',
            self::PackSmsDay => 'The training or class pass reminder that also goes by SMS',
            self::DueReminderDays => 'Reminders of what is due to be paid',
            self::RemindersFromHour => 'The day\'s reminders go out from',
            self::PromoCodeDays => 'A promo code given to a member lasts',
            self::WelcomeCodeDays => 'A referred friend\'s code lasts',
            self::RewardCodeDays => 'The code for sending a friend lasts',
            self::CheckInAgainMinutes => 'The same member can check in again after',
            self::InsideMinutes => 'Counted as inside after checking in for',
            self::AnnualLeaveDays => 'Annual leave a year',
            self::LeaveYearStarts => 'The leave year starts on',
            self::ClassLateCancelFee => 'Fee for cancelling a class late',
            self::ClassNoShowFee => 'Fee for not coming to a class',
            self::SessionLateCancelFee => 'Fee for cancelling a training session late',
            self::SessionNoShowFee => 'Fee for not coming to a training session',
        };
    }

    /**
     * The features it is about, one of them enough, or none when every gym
     * has what it is about.
     *
     * @return list<Feature>
     */
    public function features(): array
    {
        return match ($this) {
            self::ClassCancelHours, self::ClassReminderHours, self::ClassLateCancelFee, self::ClassNoShowFee => [Feature::Classes],
            self::SessionCancelHours, self::SessionReminderHours, self::SessionLateCancelFee, self::SessionNoShowFee => [Feature::Training],
            self::PackReminderDays, self::PackSmsDay => [Feature::Training, Feature::Classes],
            self::PromoCodeDays, self::WelcomeCodeDays, self::RewardCodeDays => [Feature::Offers],
            self::AnnualLeaveDays, self::LeaveYearStarts => [Feature::Shifts],
            default => [],
        };
    }

    /**
     * Whether the current gym has, or is finishing, what it is about.
     */
    public function isOfUse(): bool
    {
        $features = $this->features();

        // A fee is charged as an invoice.
        if ($this->isMoney() && ! app(Packages::class)->includes(Feature::Invoices)) {
            return false;
        }

        foreach ($features as $feature) {
            if (app(Packages::class)->shows($feature)) {
                return true;
            }
        }

        return $features === [];
    }

    /**
     * The numbers a branch may have of its own (ADR 0087): what happens at
     * one branch. The rest are the same for the whole gym.
     *
     * @return list<self>
     */
    public static function perBranch(): array
    {
        return [self::ClassCancelHours, self::SessionCancelHours, self::ClassLateCancelFee, self::ClassNoShowFee, self::SessionLateCancelFee, self::SessionNoShowFee, self::CheckInAgainMinutes, self::InsideMinutes];
    }

    /**
     * Refuse to set it at a gym that doesn't have what it is about.
     *
     * @throws NotInPackage
     */
    public function requireItsUse(): void
    {
        if (! $this->isOfUse()) {
            $packages = app(Packages::class);

            throw $packages->refusalOf($this->isMoney() && ! $packages->includes(Feature::Invoices) ? Feature::Invoices : $this->features()[0]);
        }
    }

    public function least(): int
    {
        return match ($this) {
            self::ClassCancelHours, self::SessionCancelHours, self::CheckInAgainMinutes, self::MembershipEndedMessage, self::AnnualLeaveDays, self::LeaveYearStarts,
            self::ClassLateCancelFee, self::ClassNoShowFee, self::SessionLateCancelFee, self::SessionNoShowFee => 0,
            self::DueReminderDays => -30,
            self::RemindersFromHour => 7,
            self::InsideMinutes => 15,
            default => 1,
        };
    }

    public function most(): int
    {
        return match ($this) {
            self::ClassCancelHours, self::SessionCancelHours => 72,
            self::ClassReminderHours, self::SessionReminderHours => 48,
            self::MembershipReminderDays, self::MembershipSmsDay, self::PackReminderDays, self::PackSmsDay => 30,
            self::MembershipEndedMessage => 1,
            self::DueReminderDays => 14,
            self::RemindersFromHour => 20,
            self::PromoCodeDays, self::WelcomeCodeDays, self::RewardCodeDays => 365,
            self::CheckInAgainMinutes => 240,
            self::InsideMinutes => 480,
            self::AnnualLeaveDays => 60,
            self::LeaveYearStarts => 0,
            // 10,000 ETB.
            self::ClassLateCancelFee, self::ClassNoShowFee, self::SessionLateCancelFee, self::SessionNoShowFee => 1_000_000,
        };
    }

    /**
     * Whether it is an amount of money, kept in minor units.
     */
    public function isMoney(): bool
    {
        return in_array($this, [self::ClassLateCancelFee, self::ClassNoShowFee, self::SessionLateCancelFee, self::SessionNoShowFee], true);
    }

    /**
     * Values as people and the API give them, as they are kept: an amount is
     * written as text, such as "150.00". One that can't be read is false,
     * which problemWith() refuses.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function read(array $values): array
    {
        foreach ($values as $name => $value) {
            if ($value !== null && self::from($name)->isMoney()) {
                try {
                    $values[$name] = is_string($value) ? Money::of($value)->minor : false;
                } catch (InvalidMoneyAmount) {
                    $values[$name] = false;
                }
            }
        }

        return $values;
    }

    /**
     * Values as they are kept, as the API gives them and forms show them.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function write(array $values): array
    {
        foreach ($values as $name => $value) {
            if ($value !== null && self::from($name)->isMoney()) {
                $values[$name] = Money::ofMinor((int) $value)->toDecimal();
            }
        }

        return $values;
    }

    /**
     * Whether it is a list of days, empty when it is off.
     */
    public function isDays(): bool
    {
        return in_array($this, [self::MembershipReminderDays, self::PackReminderDays, self::DueReminderDays], true);
    }

    /**
     * Whether it is only on or off.
     */
    public function isOnOrOff(): bool
    {
        return $this === self::MembershipEndedMessage;
    }

    /**
     * What there is to choose from, by value, or none when it isn't a choice.
     *
     * @return array<string, string>
     */
    public function choices(): array
    {
        return $this === self::LeaveYearStarts
            ? array_column(array_map(fn (LeaveYear $year): array => [$year->value, __($year->label())], LeaveYear::cases()), 1, 0)
            : [];
    }

    /**
     * Whether it is a number that can be turned off, kept as null.
     */
    public function canBeOff(): bool
    {
        return in_array($this, [self::ClassReminderHours, self::SessionReminderHours, self::MembershipSmsDay, self::PackSmsDay], true);
    }

    /**
     * Why it can't be set to the value, or null when it can.
     */
    public function problemWith(mixed $value): ?string
    {
        if ($this->isOnOrOff()) {
            return is_bool($value) ? null : __('Choose on or off.');
        }

        if ($this->choices() !== []) {
            return is_string($value) && isset($this->choices()[$value]) ? null : __('Choose one of these: :choices.', ['choices' => implode(', ', array_keys($this->choices()))]);
        }

        if ($this->isDays()) {
            return $this->problemWithDays($value);
        }

        if ($value === null) {
            return $this->canBeOff() ? null : __('This can\'t be turned off.');
        }

        if ($this->isMoney()) {
            return $this->allows($value) ? null : __('Choose an amount from 0 to :most.', ['most' => Money::ofMinor($this->most())->format()]);
        }

        return $this->allows($value) ? null : __('Choose a whole number from :least to :most.', ['least' => $this->least(), 'most' => $this->most()]);
    }

    /**
     * The value as it is kept: a list of days each once, the first to be sent first.
     */
    public function tidy(mixed $value): mixed
    {
        if (! $this->isDays() || ! is_array($value)) {
            return $value;
        }

        $days = array_unique($value);
        rsort($days);

        return $days;
    }

    /**
     * The value as people read it, such as "2 hours before" or "Off". A list
     * of days may be given as the log keeps it, "5, 3, 1".
     */
    public function inWords(mixed $value): string
    {
        if ($this->isDays()) {
            $days = is_array($value) ? $value : array_filter(explode(', ', (string) $value), fn (string $day): bool => $day !== '');

            return $days === [] ? __('Off') : implode(', ', array_map(fn (mixed $day): string => self::dayInWords((int) $day), $days));
        }

        if ($this->isOnOrOff()) {
            return $value === true ? __('On') : __('Off');
        }

        if ($this->choices() !== []) {
            return $this->choices()[(string) $value] ?? '';
        }

        if ($value === null) {
            return in_array($this, [self::MembershipSmsDay, self::PackSmsDay], true) ? __('No SMS') : __('Off');
        }

        $number = (int) $value;

        if ($this->isMoney()) {
            return $number === 0 ? __('No fee') : Money::ofMinor($number)->format();
        }

        return match ($this) {
            self::MembershipSmsDay, self::PackSmsDay => self::dayInWords($number),
            self::RemindersFromHour => sprintf('%02d:00', $number),
            self::PromoCodeDays, self::WelcomeCodeDays, self::RewardCodeDays => trans_choice('{1} 1 day|[2,*] :count days', $number),
            self::AnnualLeaveDays => trans_choice('{0} No days|{1} 1 day|[2,*] :count days', $number),
            self::CheckInAgainMinutes, self::InsideMinutes => trans_choice('{0} At once|{1} 1 minute|[2,*] :count minutes', $number),
            default => trans_choice('{0} It starts|{1} 1 hour before|[2,*] :count hours before', $number),
        };
    }

    /**
     * "3 days before", "On the day" or "3 days after".
     */
    public static function dayInWords(int $day): string
    {
        return $day < 0
            ? trans_choice('{1} 1 day after|[2,*] :count days after', -$day)
            : trans_choice('{0} On the day|{1} 1 day before|[2,*] :count days before', $day);
    }

    private function problemWithDays(mixed $value): ?string
    {
        if (! is_array($value) || count(array_unique($value, SORT_REGULAR)) > self::MOST_DAYS) {
            return __('Choose up to :count days.', ['count' => self::MOST_DAYS]);
        }

        foreach ($value as $day) {
            if (! $this->allows($day)) {
                return $this->least() < 0
                    ? __('Choose days up to :before before and :after after.', ['before' => $this->most(), 'after' => -$this->least()])
                    : __('Choose whole numbers from :least to :most.', ['least' => $this->least(), 'most' => $this->most()]);
            }
        }

        return null;
    }

    private function allows(mixed $value): bool
    {
        return is_int($value) && $value >= $this->least() && $value <= $this->most();
    }
}
