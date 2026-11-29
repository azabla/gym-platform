<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\SupportVisits;

use App\Domains\Organizations\Models\SupportVisit;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\SupportVisits\Pages\ListSupportVisits;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Each time the platform's admins opened the gym's staff panel to help,
 * read-only (ADR 0048): who, when, until when and why. Owners only, and
 * nothing to change.
 */
class SupportVisitResource extends Resource
{
    protected static ?string $model = SupportVisit::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::GymSetup;

    protected static ?int $navigationSort = 8;

    public static function getModelLabel(): string
    {
        return __('support visit');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Support visits');
    }

    public static function getNavigationLabel(): string
    {
        return __('Support visits');
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedLifebuoy, __('No support visits'), __('When the platform\'s admins open your panel to help, read-only, each visit shows here and you are told by SMS.'))
            ->defaultSort('started_at', 'desc')
            ->columns([
                TextColumn::make('started_at')
                    ->label(__('Opened'))
                    ->state(fn (SupportVisit $record): string => self::moment($record->started_at))
                    ->weight('semibold')
                    ->sortable(),
                TextColumn::make('until')
                    ->label(__('Until'))
                    ->state(fn (SupportVisit $record): string => self::moment($record->endedOrEndsAt())),
                TextColumn::make('admin.name')->label(__('Who')),
                TextColumn::make('reason')->label(__('Why'))->wrap(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->state(fn (SupportVisit $record): string => $record->isOpen() ? __('Open now') : __('Ended'))
                    ->badge()
                    ->color(fn (SupportVisit $record): string => $record->isOpen() ? 'info' : 'gray'),
            ])
            ->filters([
                Tables::dateRange('opened', 'started_at', __('Opened'), isMoment: true),
                TernaryFilter::make('open')
                    ->label(__('Open now'))
                    ->native(false)
                    ->queries(
                        true: fn (Builder $query) => $query->whereNull('ended_at')->where('ends_at', '>', CarbonImmutable::now()),
                        false: fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereNotNull('ended_at')->orWhere('ends_at', '<=', CarbonImmutable::now())),
                    ),
            ]);
    }

    /**
     * @return Builder<SupportVisit>
     */
    public static function getEloquentQuery(): Builder
    {
        return SupportVisit::query()->with('admin');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSupportVisits::route('/'),
        ];
    }

    private static function moment(CarbonImmutable $moment): string
    {
        $local = $moment->setTimezone(app(CurrentOrganization::class)->get()->timezone);

        return Dates::short($local).', '.$local->format('H:i');
    }
}
