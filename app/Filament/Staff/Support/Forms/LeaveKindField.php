<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support\Forms;

use App\Domains\Organizations\Enums\LeaveKind;
use Filament\Forms\Components\ToggleButtons;

/**
 * What time off is for (ADR 0085), chosen each time, as annual days come out
 * of what the person has for the year.
 */
final class LeaveKindField
{
    public static function make(): ToggleButtons
    {
        return ToggleButtons::make('kind')->label(__('Kind'))
            ->options(collect(LeaveKind::cases())->mapWithKeys(fn (LeaveKind $kind): array => [$kind->value => __($kind->label())])->all())
            ->inline()
            ->required()
            ->live()
            ->helperText(__('Annual leave comes out of their days for the year. Only days they would have worked count.'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function chosen(array $data): LeaveKind
    {
        return $data['kind'] instanceof LeaveKind ? $data['kind'] : LeaveKind::from((string) $data['kind']);
    }
}
