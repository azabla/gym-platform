<?php

declare(strict_types=1);

namespace App\Domains\Activity\Enums;

/**
 * What something a platform admin did was about (ADR 0083).
 */
enum PlatformActionKind: string
{
    case Gyms = 'gyms';
    case Support = 'support';
    case Billing = 'billing';
    case Extras = 'extras';
    case Invoices = 'invoices';
    case Plans = 'plans';
    case Admins = 'admins';
    case Platform = 'platform';
    case System = 'system';

    public function label(): string
    {
        return match ($this) {
            self::Gyms => 'Gyms',
            self::Support => 'Support',
            self::Billing => 'Billing and plan requests',
            self::Extras => 'Extras',
            self::Invoices => 'Invoices and payments',
            self::Plans => 'Platform plans',
            self::Admins => 'Admins',
            self::Platform => 'Platform settings',
            self::System => 'Health of the system',
        };
    }

    /**
     * @return list<PlatformAction>
     */
    public function actions(): array
    {
        return array_values(array_filter(PlatformAction::cases(), fn (PlatformAction $action): bool => $action->kind() === $this));
    }
}
