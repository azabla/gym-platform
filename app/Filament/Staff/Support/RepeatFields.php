<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Members\Models\Audience;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Repeats\Repetition;
use App\Filament\Staff\Support\Forms\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TimePicker;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;

/**
 * The form fields and words for something that repeats to a saved audience
 * (ADR 0066), shared by repeating offers and repeating announcements.
 */
final class RepeatFields
{
    /**
     * The audience section.
     */
    public static function audience(): Section
    {
        return Section::make(__('Audience'))
            ->description(__('Who is in it is worked out each time it goes.'))
            ->icon(Heroicon::OutlinedUserGroup)
            ->schema([
                Select::make('audience_id')->label(__('Audience'))
                    ->required()
                    ->native(false)
                    ->options(fn (): array => Audience::query()->orderBy('name')->pluck('name', 'id')->all()),
            ]);
    }

    /**
     * When it repeats: monthly on a day or weekly on a weekday, at a time,
     * from a first day until an optional last.
     */
    public static function when(): Section
    {
        return Section::make(__('When it repeats'))
            ->description(__('In the gym\'s time zone. Each run is made a day ahead, so it can be changed or cancelled alone.'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->columns(2)
            ->schema([
                Select::make('frequency')->label(__('Repeats'))
                    ->required()
                    ->native(false)
                    ->live()
                    ->options([Repetition::MONTHLY => __('Every month'), Repetition::WEEKLY => __('Every week')]),
                Select::make('day')->label(fn (Get $get): string => $get('frequency') === Repetition::WEEKLY ? __('Weekday') : __('Day of the month'))
                    ->required()
                    ->native(false)
                    ->options(fn (Get $get): array => $get('frequency') === Repetition::WEEKLY
                        ? array_combine(range(1, 7), array_map(Dates::weekday(...), range(1, 7)))
                        : array_combine(range(1, 28), array_map('strval', range(1, 28))))
                    ->helperText(fn (Get $get): ?string => $get('frequency') === Repetition::WEEKLY ? null : __('From 1 to 28, so it comes every month.')),
                TimePicker::make('time')->label(__('Time'))->seconds(false)->required()->prefixIcon(Heroicon::OutlinedClock),
                DatePicker::make('starts_on')->hint(Dates::otherCalendarHint())->label(__('Starts on'))->required(),
                DatePicker::make('ends_on')->hint(Dates::otherCalendarHint())->label(__('Last day'))->afterOrEqual('starts_on')
                    ->helperText(__('Optional; leave it empty to repeat until stopped.')),
            ]);
    }

    /**
     * The repetition chosen on the form, in the gym's time zone.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException for a day or time that doesn't read
     */
    public static function repetitionIn(array $data): Repetition
    {
        return new Repetition(
            (string) $data['frequency'],
            (int) $data['day'],
            substr((string) $data['time'], 0, 5),
            app(CurrentOrganization::class)->get()->timezone,
            (string) $data['starts_on'],
            filled($data['ends_on'] ?? null) ? (string) $data['ends_on'] : null,
        );
    }

    /**
     * "Every month on day 1 at 09:00" or "Every Wednesday at 18:30".
     */
    public static function describe(string $frequency, int $day, string $time): string
    {
        return $frequency === Repetition::WEEKLY
            ? __('Every :weekday at :time', ['weekday' => Dates::weekday($day), 'time' => $time])
            : __('Every month on day :day at :time', ['day' => $day, 'time' => $time]);
    }
}
