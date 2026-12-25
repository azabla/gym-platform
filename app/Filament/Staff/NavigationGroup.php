<?php

declare(strict_types=1);

namespace App\Filament\Staff;

use Filament\Support\Contracts\HasLabel;

/**
 * The staff panel's menu groups, in the order they appear (ADR 0033). The
 * Dashboard and the Inbox sit above them, in no group.
 */
enum NavigationGroup: string implements HasLabel
{
    case FrontDesk = 'front_desk';
    case Training = 'training';
    case Classes = 'classes';
    case Shifts = 'shifts';
    case Money = 'money';
    case GymSetup = 'gym_setup';
    case Reports = 'reports';

    public function getLabel(): string
    {
        return match ($this) {
            self::FrontDesk => __('Front desk'),
            self::Training => __('Personal training'),
            self::Classes => __('Classes'),
            self::Shifts => __('Shifts'),
            self::Money => __('Money'),
            self::GymSetup => __('Gym setup'),
            self::Reports => __('Reports'),
        };
    }
}
