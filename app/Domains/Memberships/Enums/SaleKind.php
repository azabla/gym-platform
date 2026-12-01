<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Enums;

/**
 * What a gym sells that a discount can apply to (ADR 0058): a plan, a
 * training package or a class pass.
 */
enum SaleKind: string
{
    case Plan = 'plan';
    case Training = 'training';
    case ClassPass = 'class_pass';

    public function label(): string
    {
        return match ($this) {
            self::Plan => 'Membership',
            self::Training => 'Training',
            self::ClassPass => 'Class pass',
        };
    }
}
