<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;

/**
 * Members, branches and staff the gym's platform plan allows no more of
 * (ADR 0081): the button to add one stays where it was, can't be pressed,
 * and the page says why.
 */
final class PlanLimits
{
    /**
     * Why no more can be added, or null when there is room.
     */
    public static function refusal(Limit $limit): ?string
    {
        return app(Packages::class)->refusalToAdd($limit)?->getMessage();
    }

    /**
     * @template TAction of Action
     *
     * @param  TAction  $add
     * @return TAction
     */
    public static function on(Action $add, Limit $limit): Action
    {
        return $add
            ->disabled(fn (): bool => self::refusal($limit) !== null)
            ->tooltip(fn (): ?string => self::refusal($limit));
    }

    /**
     * Stops a page's form when the last place was taken while it was filled in.
     *
     * @throws Halt
     */
    public static function haltWhenFull(Limit $limit): void
    {
        $refusal = self::refusal($limit);

        if ($refusal !== null) {
            Notification::make()->danger()->title($refusal)->send();

            throw new Halt;
        }
    }
}
