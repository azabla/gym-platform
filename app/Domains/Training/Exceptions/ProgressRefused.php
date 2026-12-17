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

    public static function outOfRange(Measure $measure, ?string $field = null): self
    {
        return new self(__(':measure must be from :least to :most.', [
            'measure' => __($measure->label()),
            'least' => $measure->format($measure->least()),
            'most' => $measure->format($measure->most()),
        ]), $field ?? $measure->value);
    }

    public static function inTheFuture(): self
    {
        return new self(__('A measurement can\'t be dated in the future.'), 'taken_on');
    }

    public static function memberArchived(): self
    {
        return new self(__('This member is archived.'), 'member_id');
    }

    public static function nothingToStartFrom(Measure $measure): self
    {
        return new self(__('Record the member\'s :measure first, to set a goal from it.', ['measure' => mb_strtolower(__($measure->label()))]), 'measure');
    }

    public static function alreadyThere(): self
    {
        return new self(__('The target is where the member is now. Choose another.'), 'target');
    }

    public static function byDayPassed(): self
    {
        return new self(__('The goal\'s day can\'t be before today.'), 'by_on');
    }

    public static function goalAlreadyOpen(Measure $measure): self
    {
        return new self(__('There is already a goal for :measure. Stop it first.', ['measure' => mb_strtolower(__($measure->label()))]), 'measure');
    }

    public static function goalOver(): self
    {
        return new self(__('This goal is already reached or stopped.'), 'goal');
    }
}
