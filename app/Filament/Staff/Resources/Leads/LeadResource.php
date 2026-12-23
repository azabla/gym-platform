<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Leads;

use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Enums\LeadStatus;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\LeadNote;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Leads\Pages\ListLeads;
use App\Filament\Staff\Resources\Leads\Pages\ViewLead;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Leads: people who asked about joining (ADR 0075), with who follows them
 * up and when, their free trial and whether they joined. Staff limited to
 * some branches see theirs and those with no branch. The menu counts the
 * follow-ups due.
 */
class LeadResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = Lead::class;

    protected static ?string $slug = 'leads';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::FrontDesk;

    protected static ?int $navigationSort = 6;

    protected static ?string $recordTitleAttribute = 'full_name';

    public static function getModelLabel(): string
    {
        return __('lead');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Leads');
    }

    public static function getNavigationLabel(): string
    {
        return __('Leads');
    }

    /**
     * How many open leads are to be followed up today or before.
     */
    public static function getNavigationBadge(): ?string
    {
        $due = self::getEloquentQuery()->dueBy(self::today())->count();

        return $due === 0 ? null : (string) $due;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('At a glance'))
                    ->icon(Heroicon::OutlinedSparkles)
                    ->schema([
                        Grid::make(['default' => 2, 'lg' => 4])->schema([
                            TextEntry::make('status')->label(__('Status'))
                                ->badge()
                                ->formatStateUsing(fn (LeadStatus $state): string => Badges::label($state))
                                ->color(fn (LeadStatus $state): string => Badges::color($state))
                                ->icon(fn (LeadStatus $state): ?Heroicon => Badges::icon($state)),
                            TextEntry::make('next_follow_up_on')->label(__('Follow up on'))
                                ->placeholder(__('No day set'))
                                ->weight(FontWeight::Bold)
                                ->color(fn (Lead $record): ?string => self::isDue($record) ? 'danger' : null)
                                ->formatStateUsing(fn (CarbonImmutable $state): string => Dates::long($state)),
                            TextEntry::make('assignedTo.user.name')->label(__('Assigned to'))->placeholder(__('Nobody')),
                            TextEntry::make('trial_started_at')->label(__('Trial started'))
                                ->placeholder(__('No trial yet'))
                                ->formatStateUsing(fn (Lead $record): string => self::dayOf($record->trial_started_at)),
                        ]),
                    ]),
                Section::make(__('Details'))
                    ->icon(Heroicon::OutlinedUser)
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('full_name')->label(__('Name'))->weight(FontWeight::SemiBold),
                        TextEntry::make('phone')->label(__('Phone'))->copyable()->url(fn (Lead $record): string => "tel:{$record->phone}"),
                        TextEntry::make('email')->label(__('Email'))->placeholder(__('None')),
                        TextEntry::make('source')->label(__('Where they came from'))
                            ->formatStateUsing(fn (LeadSource $state): string => Badges::label($state)),
                        TextEntry::make('branch.name')->label(__('Branch'))->badge()->color('gray')->placeholder(__('Not sure yet')),
                        TextEntry::make('added')->label(__('Added'))
                            ->state(fn (Lead $record): string => $record->added_by_staff_id === null
                                ? self::dayOf($record->created_at)
                                : __(':date by :name', ['date' => self::dayOf($record->created_at), 'name' => (string) $record->addedBy?->user?->name])),
                        TextEntry::make('referredBy.full_name')->label(__('Sent by'))
                            ->visible(fn (Lead $record): bool => $record->referred_by_member_id !== null)
                            ->url(fn (Lead $record): ?string => $record->referredBy !== null && ! $record->referredBy->trashed() && MemberResource::canView($record->referredBy) ? MemberResource::getUrl('view', ['record' => $record->referredBy]) : null),
                        TextEntry::make('interest')->label(__('What they want'))->placeholder(__('Not said'))->columnSpanFull(),
                        TextEntry::make('member.full_name')->label(__('Member'))
                            ->visible(fn (Lead $record): bool => $record->member_id !== null)
                            ->url(fn (Lead $record): ?string => $record->member !== null && MemberResource::canView($record->member) ? MemberResource::getUrl('view', ['record' => $record->member_id]) : null),
                        TextEntry::make('lost_reason')->label(__('Why they were lost'))
                            ->visible(fn (Lead $record): bool => $record->lost_at !== null),
                    ]),
                Section::make(__('History'))
                    ->description(__('Calls, texts, visits and notes, newest first.'))
                    ->icon(Heroicon::OutlinedClock)
                    ->schema([
                        TextEntry::make('history')
                            ->hiddenLabel()
                            ->state(fn (Lead $record): array => self::historyOf($record))
                            ->placeholder(__('Nothing logged yet.'))
                            ->listWithLineBreaks()
                            ->bulleted(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedMegaphone, __('No leads here'), __('Add someone who asked about joining with Add lead, or change the filters.'))
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['branch', 'assignedTo.user', 'referredBy']))
            ->searchPlaceholder(__('Name or phone'))
            ->columns([
                TextColumn::make('full_name')->label(__('Name'))->weight(FontWeight::SemiBold)->searchable()->sortable(),
                TextColumn::make('phone')->label(__('Phone'))
                    ->copyable()
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $digits = ltrim((string) preg_replace('/\D/', '', $search), '0');

                        return $digits === '' ? $query->whereRaw('false') : $query->where('phone', 'like', "%{$digits}%");
                    }),
                Tables::badge('status', __('Status')),
                TextColumn::make('next_follow_up_on')->label(__('Follow up on'))
                    ->formatStateUsing(Dates::asDate())
                    ->color(fn (Lead $record): ?string => self::isDue($record) ? 'danger' : null)
                    ->placeholder(__('No day set'))
                    ->sortable(),
                TextColumn::make('source')->label(__('Where they came from'))->formatStateUsing(fn (LeadSource $state): string => Badges::label($state))->toggleable(),
                TextColumn::make('branch.name')->label(__('Branch'))->badge()->color('gray')->placeholder(__('Not sure yet'))->toggleable(),
                TextColumn::make('assignedTo.user.name')->label(__('Assigned to'))->placeholder(__('Nobody'))->toggleable(),
                TextColumn::make('created_at')->label(__('Added'))->formatStateUsing(fn (Lead $record): string => self::dayOf($record->created_at))->sortable()->toggleable(),
                TextColumn::make('referredBy.full_name')->label(__('Sent by'))->placeholder(__('Nobody'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('interest')->label(__('What they want'))->limit(40)->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->native(false)->multiple()->options(Badges::options(LeadStatus::class)),
                Filter::make('due')->label(__('To follow up today'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereIn('status', LeadStatus::open())->where('next_follow_up_on', '<=', self::today()->toDateString())),
                SelectFilter::make('source')->label(__('Where they came from'))->native(false)->options(Badges::options(LeadSource::class)),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->relationship('branch', 'name', fn (Builder $query): Builder => self::onlyTheirBranches($query)),
                SelectFilter::make('assigned')->label(__('Assigned to'))
                    ->native(false)
                    ->options(fn (): array => LeadActions::whoMayFollowUp(null))
                    ->attribute('assigned_staff_id'),
                Tables::dateRange('added', 'created_at', __('Added'), isMoment: true),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * The leads the staff member works with.
     *
     * @return Builder<Lead>
     */
    public static function getEloquentQuery(): Builder
    {
        return Lead::query()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeads::route('/'),
            'view' => ViewLead::route('/{record}'),
        ];
    }

    private static function isDue(Lead $lead): bool
    {
        return $lead->isOpen() && $lead->next_follow_up_on !== null && $lead->next_follow_up_on->lessThanOrEqualTo(self::today());
    }

    /**
     * "24 Dec 2026, Call by Hana Girma: Wants a morning plan".
     *
     * @return list<string>
     */
    private static function historyOf(Lead $lead): array
    {
        return $lead->notes()->with('staff.user')->orderByDesc('id')->limit(100)->get()
            ->map(function (LeadNote $note): string {
                $what = Badges::label($note->kind);
                $by = $note->staff_id === null ? $what : __(':what by :name', ['what' => $what, 'name' => (string) $note->staff?->user?->name]);

                return self::dayOf($note->created_at).", {$by}: {$note->body}";
            })
            ->values()
            ->all();
    }

    /**
     * The gym's day of a moment.
     */
    private static function dayOf(?CarbonInterface $moment): string
    {
        return $moment === null ? '' : Dates::short(CarbonImmutable::parse($moment->toImmutable()->setTimezone(app(CurrentOrganization::class)->get()->timezone)->toDateString()));
    }

    /**
     * @param  Builder<Branch>  $query
     * @return Builder<Branch>
     */
    private static function onlyTheirBranches(Builder $query): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return $branchIds === null ? $query : $query->whereKey($branchIds);
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
