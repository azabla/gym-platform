<?php

declare(strict_types=1);

namespace App\Domains\Training\Exceptions;

use App\Domains\Training\Enums\Measure;
use DomainException;

/**
 * A measurement or goal the rules of member progress refuse (ADR 0074). The
 * field names the request field the message belongs to.
 */
final class ProgressRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function nothingMeasured(): self
    {
        return new self(__('Enter at least one measurement.'), 'measures');
    }

    public static function outOfRange(Measure $measure): self
    {
        return new self(__(':measure must be from :least to :most.', [
            'measure' => __($measure->label()),
            'least' => $measure->format($measure->least()),
            'most' => $measure->format($measure->most()),
        ]), $measure->value);
    }

    public static function inTheFuture(): self
    {
        return new self(__('A measurement can\'t be dated in the future.'), 'taken_on');
    }

    public static function memberArchived(): self
    {
        return new self(__('This member is archived.'), 'member_id');
    }
}
