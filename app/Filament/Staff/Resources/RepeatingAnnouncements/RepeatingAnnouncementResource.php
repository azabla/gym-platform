<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingAnnouncements;

use App\Domains\Announcements\Models\Announcement;
use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Concerns\ShowsGymTime;
use App\Filament\Staff\Resources\RepeatingAnnouncements\Pages\CreateRepeatingAnnouncement;
use App\Filament\Staff\Resources\RepeatingAnnouncements\Pages\EditRepeatingAnnouncement;
use App\Filament\Staff\Resources\RepeatingAnnouncements\Pages\ListRepeatingAnnouncements;
use App\Filament\Staff\Resources\RepeatingAnnouncements\Pages\ViewRepeatingAnnouncement;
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
 * Announcements that repeat to a saved audience (ADR 0066): each run is an
 * announcement made a day ahead, listed under Announcements, where it can
 * be changed or cancelled alone. Managers see those they made; owners
 * every one.
 */
class RepeatingAnnouncementResource extends Resource
{
    use ShowsGymTime, TranslatesItsLabels;

    protected static ?string $model = RepeatingAnnouncement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::FrontDesk;

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            RepeatFields::audience(),
            Section::make(__('Message'))
                ->description(__('Members see it in the app\'s inbox, and as a push on their phone if they allow them.'))
                ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                ->schema([
                    TextInput::make('title')->label(__('Title'))->required()->maxLength(80)->placeholder(__('We miss you')),
                    Textarea::make('body')->label(__('Message'))->required()->maxLength(1000)->rows(4)->autosize(),
                ]),
            RepeatFields::when(),
        ])->columns(1);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Repeating announcement'))
                ->icon(Heroicon::OutlinedArrowPath)
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('title')->label(__('Title'))->weight(FontWeight::SemiBold),
                    TextEntry::make('audience.name')->label(__('Audience')),
                    TextEntry::make('repeats')->label(__('Repeats'))->state(fn (RepeatingAnnouncement $record): string => self::patternOf($record)),
                    TextEntry::make('body')->label(__('Message'))->columnSpanFull(),
                    TextEntry::make('next_run_at')->label(__('Next run'))->placeholder(__('Stopped'))->formatStateUsing(Dates::asDateTime(self::gymTimezone())),
                ]),
            Section::make(__('Recent runs'))
                ->icon(Heroicon::OutlinedMegaphone)
                ->schema([
                    TextEntry::make('recent_runs')->hiddenLabel()->listWithLineBreaks()->placeholder(__('No run yet'))
                        ->state(fn (RepeatingAnnouncement $record): array => $record->runs()->latest('send_at')->limit(10)->get()
                            ->map(fn (Announcement $run): string => Dates::asDateTime(self::gymTimezone())($run->send_at).' · '.Badges::label($run->status()).($run->recipients_count !== null ? ' · '.trans_choice('{1} 1 member|[0,*] :count members', $run->recipients_count) : ''))
                            ->all()),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedArrowPath, __('No repeating announcements'), __('Send an announcement to a saved audience every month or week.'))
            ->defaultSort('next_run_at')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['audience', 'createdBy.user']))
            ->searchPlaceholder(__('Title'))
            ->columns([
                TextColumn::make('title')->label(__('Title'))->weight(FontWeight::SemiBold)->searchable()
                    ->description(fn (RepeatingAnnouncement $record): string => str($record->body)->limit(70)->toString()),
                TextColumn::make('audience.name')->label(__('Audience'))->badge()->color('gray'),
                TextColumn::make('repeats')->label(__('Repeats'))->state(fn (RepeatingAnnouncement $record): string => self::patternOf($record)),
                TextColumn::make('next_run_at')->label(__('Next run'))->placeholder(__('Stopped'))->formatStateUsing(Dates::asDateTime(self::gymTimezone()))->sortable(),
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
                EditAction::make()->visible(fn (RepeatingAnnouncement $record): bool => self::canEdit($record)),
                self::stopAction(),
            ]);
    }

    /**
     * @return Builder<RepeatingAnnouncement>
     */
    public static function getEloquentQuery(): Builder
    {
        return RepeatingAnnouncement::query()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRepeatingAnnouncements::route('/'),
            'create' => CreateRepeatingAnnouncement::route('/create'),
            'view' => ViewRepeatingAnnouncement::route('/{record}'),
            'edit' => EditRepeatingAnnouncement::route('/{record}/edit'),
        ];
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof RepeatingAnnouncement && $record->stopped_at === null && parent::canEdit($record);
    }

    public static function stopAction(): Action
    {
        return Action::make('stop')
            ->label(__('Stop'))
            ->icon(Heroicon::OutlinedStopCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedStopCircle)
            ->modalHeading(__('Stop repeating this announcement?'))
            ->modalDescription(__('No more runs are made, and the next one already made is cancelled.'))
            ->visible(fn (RepeatingAnnouncement $record): bool => $record->stopped_at === null && Gate::allows('update', $record))
            ->action(function (RepeatingAnnouncement $record): void {
                $record->stop();
                Notification::make()->success()->title(__('Stopped repeating.'))->send();
            });
    }

    private static function patternOf(RepeatingAnnouncement $record): string
    {
        return RepeatFields::describe($record->frequency, $record->day, $record->time);
    }
}
