<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Trainers;

use Carbon\CarbonImmutable;

/**
 * A time a trainer is taken (ADR 0056): a personal training session, a group
 * class, or a weekly class whose class isn't made yet. The key names the
 * thing ("session:12", "class:7", "slot:3"), so a check can leave out the
 * one being changed.
 */
final readonly class BusyTime
{
    public const SESSION = 'session';

    public const GROUP_CLASS = 'class';

    public const SLOT = 'slot';

    public function __construct(
        public string $kind,
        public int $id,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
    ) {}

    public function key(): string
    {
        return "{$this->kind}:{$this->id}";
    }

    /**
     * Whether it overlaps the time from the first moment up to the second.
     */
    public function overlaps(CarbonImmutable $startsAt, CarbonImmutable $endsAt): bool
    {
        return $this->startsAt->lessThan($endsAt) && $this->endsAt->greaterThan($startsAt);
    }

    /**
     * Whether it is a class, made or still to be made from the timetable.
     */
    public function isAClass(): bool
    {
        return $this->kind !== self::SESSION;
    }
}
