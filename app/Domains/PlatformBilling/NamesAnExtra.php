<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling;

use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;

/**
 * An extra, or its line on an invoice, says what it is (ADR 0083): a feature,
 * or so many more of what the plan limits.
 *
 * @property Feature|null $feature
 * @property Limit|null $limit
 * @property int|null $how_many
 */
trait NamesAnExtra
{
    /**
     * "Group classes", or "Members: 50 more", in the reader's language.
     */
    public function name(): string
    {
        return $this->limit === null
            ? __((string) $this->feature?->label())
            : __(':what: :count more', ['what' => __($this->limit->shortLabel()), 'count' => number_format((int) $this->how_many)]);
    }
}
