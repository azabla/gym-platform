<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingOffers;

use App\Domains\Memberships\Enums\ScheduledOfferStatus;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Concerns\ShowsGymTime;
use App\Filament\Staff\Resources\RepeatingOffers\Pages\CreateRepeatingOffer;
use App\Filament\Staff\Resources\RepeatingOffers\Pages\EditRepeatingOffer;
use App\Filament\Staff\Resources\RepeatingOffers\Pages\ListRepeatingOffers;
use App\Filament\Staff\Resources\RepeatingOffers\Pages\ViewRepeatingOffer;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\RepeatFields;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Offers that repeat to a saved audience (ADR 0066): each run is a
 * scheduled offer made a day ahead, listed under Scheduled offers, where
 * it can be changed or cancelled alone. Managers see those they made;
 * owners every one.
 */
class RepeatingOfferResource extends Resource
{
    use ShowsGymTime, TranslatesItsLabels;

    protected static ?string $model = RepeatingOffer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::GymSetup;

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'offer';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            RepeatFields::audience(),
            Section::make(__('The offer'))
                ->description(__('Each member in the audience when it goes gets their own code, unless they still hold an unused one from an earlier run.'))
                ->icon(Heroicon::OutlinedGift)
                ->columns(2)
                ->schema([
                    TextInput::make('offer')->label(__('Offer'))->required()->maxLength(60)->placeholder(__('Come back')),
                    TextInput::make('discount')->label(__('Discount'))->required()->maxLength(20)->placeholder('20% or 500'),
                    TextInput::make('valid_days')->label(__('Codes last'))->required()->integer()->minValue(1)->maxValue(RepeatingOffer::MOST_VALID_DAYS)
                        ->suffix(__('days'))->default(RepeatingOffer::VALID_DAYS),
                    Textarea::make('note')->label(__('Why it was given'))->maxLength(200)->rows(2)->helperText(__('For staff only; the member doesn\'t see it.')),
                    Toggle::make('covers_plans')->label(__('Memberships'))->default(true),
                    Toggle::make('covers_training')->label(__('Personal training'))->default(true),
                    Toggle::make('covers_class_passes')->label(__('Class passes'))->default(true),
                ]),
            RepeatFields::when(),
        ])->columns(1);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Repeating offer'))
                ->icon(Heroicon::OutlinedArrowPath)
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('offer')->label(__('Offer'))->weight(FontWeight::SemiBold),
                    TextEntry::make('audience.name')->label(__('Audience')),
                    TextEntry::make('repeats')->label(__('Repeats'))->state(fn (RepeatingOffer $record): string => self::patternOf($record)),
                    TextEntry::make('discount')->label(__('Discount')),
                    TextEntry::make('valid_days')->label(__('Codes last'))->formatStateUsing(fn (int $state): string => __(':count days', ['count' => $state])),
                    TextEntry::make('next_run_at')->label(__('Next run'))->placeholder(__('Stopped'))->formatStateUsing(Dates::asDateTime(self::gymTimezone())),
                ]),
            Section::make(__('Recent runs'))
                ->icon(Heroicon::OutlinedGift)
                ->schema([
                    TextEntry::make('recent_runs')->hiddenLabel()->listWithLineBreaks()->placeholder(__('No run yet'))
                        ->state(fn (RepeatingOffer $record): array => $record->runs()->latest('send_at')->limit(10)->get()
                            ->map(fn (ScheduledOffer $run): string => Dates::asDateTime(self::gymTimezone())($run->send_at).' · '.Badges::label($run->status()).($run->status() === ScheduledOfferStatus::Given ? ' · '.__(':given given, :skipped skipped', ['given' => (int) $run->given_count, 'skipped' => (int) $run->skipped_count]) : ''))
                            ->all()),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedArrowPath, __('No repeating offers'), __('Make an offer go to a saved audience every month or week.'))
            ->defaultSort('next_run_at')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['audience', 'createdBy.user'])->withCount(['runs as given_runs_count' => fn (Builder $runs): Builder => $runs->whereNotNull('sent_at')]))
            ->searchPlaceholder(__('Offer'))
            ->columns([
                TextColumn::make('offer')->label(__('Offer'))->weight(FontWeight::SemiBold)->searchable()
                    ->description(fn (RepeatingOffer $record): string => __(':discount off, for :days days', ['discount' => $record->discount, 'days' => $record->valid_days])),
                TextColumn::make('audience.name')->label(__('Audience'))->badge()->color('gray'),
                TextColumn::make('repeats')->label(__('Repeats'))->state(fn (RepeatingOffer $record): string => self::patternOf($record)),
                TextColumn::make('next_run_at')->label(__('Next run'))->placeholder(__('Stopped'))->formatStateUsing(Dates::asDateTime(self::gymTimezone()))->sortable(),
                TextColumn::make('given_runs_count')->label(__('Given'))->alignEnd(),
                TextColumn::make('createdBy.user.name')->label(__('Made by'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('stopped')->label(__('Stopped'))
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('stopped_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('stopped_at'),
                    ),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()->visible(fn (RepeatingOffer $record): bool => self::canEdit($record)),
                self::stopAction(),
            ]);
    }

    /**
     * @return Builder<RepeatingOffer>
     */
    public static function getEloquentQuery(): Builder
    {
        return RepeatingOffer::query()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRepeatingOffers::route('/'),
            'create' => CreateRepeatingOffer::route('/create'),
            'view' => ViewRepeatingOffer::route('/{record}'),
            'edit' => EditRepeatingOffer::route('/{record}/edit'),
        ];
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof RepeatingOffer && $record->stopped_at === null && parent::canEdit($record);
    }

    public static function stopAction(): Action
    {
        return Action::make('stop')
            ->label(__('Stop'))
            ->icon(Heroicon::OutlinedStopCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedStopCircle)
            ->modalHeading(__('Stop repeating this offer?'))
            ->modalDescription(__('No more runs are made, and the next one already made is cancelled. Codes already given stay.'))
            ->visible(fn (RepeatingOffer $record): bool => $record->stopped_at === null && Gate::allows('update', $record))
            ->action(function (RepeatingOffer $record): void {
                $record->stop();
                Notification::make()->success()->title(__('Stopped repeating.'))->send();
            });
    }

    private static function patternOf(RepeatingOffer $record): string
    {
        return RepeatFields::describe($record->frequency, $record->day, $record->time);
    }
}
