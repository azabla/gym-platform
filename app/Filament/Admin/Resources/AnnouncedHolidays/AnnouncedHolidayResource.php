<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\AnnouncedHolidays;

use App\Domains\Organizations\Models\AnnouncedHoliday;
use App\Domains\Shared\EthiopianCalendar\EthiopianDate;
use App\Domains\Shared\EthiopianCalendar\PublicHoliday;
use App\Filament\Admin\Resources\AnnouncedHolidays\Pages\ListAnnouncedHolidays;
use App\Filament\Admin\Support\AdminAccess;
use App\Filament\Admin\Support\ChecksTheKindOfAdmin;
use App\Filament\Staff\Support\Tables;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The days of the Islamic public holidays, which depend on the moon (ADR
 * 0051): seeded with the expected dates, and corrected here by platform
 * admins when the day is announced. Every gym's holiday list reads them.
 */
class AnnouncedHolidayResource extends Resource
{
    use ChecksTheKindOfAdmin;

    protected static ?string $model = AnnouncedHoliday::class;

    protected static ?string $modelLabel = 'holiday date';

    protected static ?string $navigationLabel = 'Holidays';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'holidays';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('holiday')
                ->native(false)
                ->options(collect(PublicHoliday::announced())->mapWithKeys(fn (PublicHoliday $holiday): array => [$holiday->value => $holiday->label()])->all())
                ->required(),
            DatePicker::make('date')
                ->native(false)
                ->displayFormat('j M Y')
                ->required()
                ->helperText('The day announced. Gyms\' holiday lists change at once; closures they already added stay as they are.')
                ->rules(fn (Get $get, ?AnnouncedHoliday $record): array => [self::onceAYear(is_string($get('holiday')) ? $get('holiday') : null, $record)]),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedCalendarDays, 'No holiday dates', 'Add the day an Eid or Mawlid falls on with New holiday date.')
            ->defaultSort('date')
            ->columns([
                TextColumn::make('holiday')
                    ->formatStateUsing(fn (PublicHoliday $state): string => $state->label())
                    ->weight(FontWeight::SemiBold),
                TextColumn::make('date')->date('l j M Y')->sortable(),
                TextColumn::make('ethiopian')
                    ->label('Ethiopian date')
                    ->state(fn (AnnouncedHoliday $record): string => EthiopianDate::fromGregorian($record->date->toDateString())->dayAndMonth().' '.EthiopianDate::fromGregorian($record->date->toDateString())->year)
                    ->color('gray'),
                TextColumn::make('updated_at')->label('Last changed')->since()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('holiday')
                    ->native(false)
                    ->options(collect(PublicHoliday::announced())->mapWithKeys(fn (PublicHoliday $holiday): array => [$holiday->value => $holiday->label()])->all()),
                Filter::make('upcoming')
                    ->label('Coming only')
                    ->toggle()
                    ->default()
                    ->query(fn (Builder $query): Builder => $query->where('date', '>=', CarbonImmutable::today()->toDateString())),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalHeading('Correct the date')
                    ->using(function (AnnouncedHoliday $record, array $data): void {
                        $record->correct(PublicHoliday::from((string) $data['holiday']), CarbonImmutable::parse((string) $data['date']), AdminAccess::admin());
                    }),
                DeleteAction::make()
                    ->using(function (AnnouncedHoliday $record): bool {
                        $record->remove(AdminAccess::admin());

                        return true;
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAnnouncedHolidays::route('/'),
        ];
    }

    /**
     * Each holiday once in a Gregorian year: correct the date rather than add another.
     */
    private static function onceAYear(?string $holiday, ?AnnouncedHoliday $record): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($holiday, $record): void {
            $year = is_string($value) ? substr($value, 0, 4) : null;

            if ($year === null || $holiday === null) {
                return;
            }

            $taken = AnnouncedHoliday::query()
                ->where('holiday', $holiday)
                ->whereYear('date', (int) $year)
                ->when($record !== null, fn (Builder $query) => $query->whereKeyNot($record->getKey()))
                ->exists();

            if ($taken) {
                $fail('This holiday already has a date in '.$year.'. Correct that one instead.');
            }
        };
    }
}
