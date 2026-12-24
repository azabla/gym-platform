<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\TrainingPacks;

use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Models\Payment;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Enums\TrainingPackStatus;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Models\TrainingPack;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\TrainingPacks\Pages\ListTrainingPacks;
use App\Filament\Staff\Resources\TrainingPacks\Pages\ViewTrainingPack;
use App\Filament\Staff\Resources\TrainingPacks\RelationManagers\SessionsRelationManager;
use App\Filament\Staff\Support\ActivityHistory;
use App\Filament\Staff\Support\AgreedParts;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Members' personal training (ADR 0052): each pack with its member, trainer,
 * dates, status and money. Staff limited to some branches see the packs sold
 * at theirs; a trainer sees only the packs they train, and no money.
 */
class TrainingPackResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = TrainingPack::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Training;

    protected static ?int $navigationSort = 1;

    /**
     * The current page's balances, keyed by pack id.
     *
     * @var array{key: string, balances: array<int, MembershipBalance>}|null
     */
    private static ?array $page = null;

    public static function getModelLabel(): string
    {
        return __('training');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Members\' training');
    }

    public static function getNavigationLabel(): string
    {
        return self::isTrainer() ? __('My clients') : __('Members\' training');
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
                                ->state(fn (TrainingPack $record): TrainingPackStatus => self::statusOf($record))
                                ->formatStateUsing(fn (TrainingPackStatus $state): string => Badges::label($state))
                                ->color(fn (TrainingPackStatus $state): string => Badges::color($state))
                                ->icon(fn (TrainingPackStatus $state): ?Heroicon => Badges::icon($state)),
                            TextEntry::make('sessions_left')->label(__('Sessions left'))
                                ->state(fn (TrainingPack $record): string => __(':left of :count', ['left' => $record->sessionsLeft(), 'count' => $record->sessions_count]))
                                ->weight(FontWeight::Bold)
                                ->color('info'),
                            TextEntry::make('price')->label(__('Price'))
                                ->state(fn (TrainingPack $record): string => $record->price->format())
                                ->weight(FontWeight::Bold)
                                ->visible(self::seesMoney(...)),
                            TextEntry::make('amount_paid')
                                ->label(__('Paid'))
                                ->state(fn (TrainingPack $record): string => self::balanceOf($record)->amountPaid->format())
                                ->color('success')
                                ->weight(FontWeight::Bold)
                                ->visible(self::seesMoney(...)),
                            TextEntry::make('balance_due')
                                ->label(__('Still owed'))
                                ->state(fn (TrainingPack $record): string => self::balanceOf($record)->balanceDue->format())
                                ->color(fn (TrainingPack $record): string => self::balanceOf($record)->balanceDue->isPositive() ? 'danger' : 'gray')
                                ->weight(FontWeight::Bold)
                                ->visible(self::seesMoney(...)),
                        ]),
                    ]),
                Section::make(__('Training'))
                    ->icon(Heroicon::OutlinedRectangleStack)
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('member.full_name')
                            ->label(__('Member'))
                            ->weight(FontWeight::SemiBold)
                            ->url(fn (TrainingPack $record): ?string => MemberResource::canView($record->member) ? MemberResource::getUrl('view', ['record' => $record->member_id]) : null),
                        TextEntry::make('package.name')->label(__('Training package'))->badge()->color('primary'),
                        TextEntry::make('trainer.user.name')->label(__('Trainer'))->icon(Heroicon::OutlinedUser),
                        TextEntry::make('sessions_count')->label(__('Sessions'))
                            ->formatStateUsing(fn (int $state): string => trans_choice('{1} 1 session|[2,*] :count sessions', $state)),
                        TextEntry::make('starts_on')->label(__('Starts'))->formatStateUsing(Dates::asDate()),
                        TextEntry::make('ends_on')->label(__('Use by'))->formatStateUsing(Dates::asDate()),
                        TextEntry::make('branch.name')->label(__('Branch'))->badge()->color('gray'),
                        TextEntry::make('sold')
                            ->label(__('Sold'))
                            ->state(fn (TrainingPack $record): string => ($record->sold_in_app ? __('In the app') : __('By :name', ['name' => (string) $record->soldBy?->user?->name]))
                                .($record->created_at === null ? '' : ', '.Dates::short($record->created_at->setTimezone(self::gymTimezone())))),
                        TextEntry::make('cancel_reason')
                            ->label(__('Why it was cancelled'))
                            ->visible(fn (TrainingPack $record): bool => $record->cancelled_at !== null),
                    ]),
                AgreedParts::section(),
                ActivityHistory::section(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedUserGroup, __('No training here'), __('Sell training from a member\'s page, or change the filters.'))
            ->defaultSort('starts_on', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['member', 'package', 'trainer.user', 'branch']))
            ->searchPlaceholder(__('Member name'))
            ->columns([
                TextColumn::make('member.full_name')
                    ->label(__('Member'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (TrainingPack $record): string => (string) $record->member?->phone)
                    ->searchable(),
                TextColumn::make('package.name')->label(__('Training package'))->badge()->color('primary'),
                TextColumn::make('trainer.user.name')->label(__('Trainer'))->icon(Heroicon::OutlinedUser),
                Tables::badge('status')
                    ->state(fn (TrainingPack $record): TrainingPackStatus => self::statusOf($record)),
                TextColumn::make('sessions_left')->label(__('Sessions left'))
                    ->state(fn (TrainingPack $record): string => __(':left of :count', ['left' => $record->sessionsLeft(), 'count' => $record->sessions_count]))
                    ->badge()
                    ->color(fn (TrainingPack $record): string => $record->sessionsLeft() === 0 ? 'gray' : 'info'),
                TextColumn::make('starts_on')->label(__('Starts'))->formatStateUsing(Dates::asDate())->sortable(),
                TextColumn::make('ends_on')->label(__('Use by'))->formatStateUsing(Dates::asDate())->sortable(),
                Tables::money('price', fn (TrainingPack $record) => $record->price)
                    ->visible(self::seesMoney(...)),
                Tables::money('balance_due', fn (TrainingPack $record, HasTable $livewire) => self::pageBalanceOf($record, $livewire)->balanceDue, __('Owed'))
                    ->color(fn (TrainingPack $record, HasTable $livewire): string => self::pageBalanceOf($record, $livewire)->balanceDue->isPositive() ? 'danger' : 'gray')
                    ->visible(self::seesMoney(...)),
                TextColumn::make('branch.name')->label(__('Branch'))->badge()->color('gray')->toggleable(),
                TextColumn::make('created_at')->label(__('Sold on'))->formatStateUsing(Dates::asDate(self::gymTimezone()))->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('member')->label(__('Member'))
                    ->native(false)
                    ->relationship('member', 'full_name')
                    ->searchable(),
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options(Badges::options(TrainingPackStatus::class))
                    ->query(fn (Builder $query, array $data): Builder => self::withStatus($query, $data['value'] ?? null)),
                Filter::make('running_low')->label(__('Running low or ending soon'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => self::runningLow($query)),
                SelectFilter::make('trainer')->label(__('Trainer'))
                    ->native(false)
                    ->visible(fn (): bool => ! self::isTrainer())
                    ->options(fn (): array => Staff::query()->withTrashed()->where('role', StaffRole::Trainer)->with('user')->get()
                        ->mapWithKeys(fn (Staff $staff): array => [$staff->id => (string) $staff->user?->name])
                        ->sort()
                        ->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('trainer_staff_id', (int) $data['value'])
                        : $query),
                SelectFilter::make('package')->label(__('Training package'))
                    ->native(false)
                    ->relationship('package', 'name', fn (Builder $query): Builder => $query->withoutGlobalScope(SoftDeletingScope::class)),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->relationship('branch', 'name', fn (Builder $query): Builder => self::onlyTheirBranches($query)),
                TernaryFilter::make('sold_in_app')
                    ->label(__('Where sold'))
                    ->native(false)
                    ->placeholder(__('Anywhere'))
                    ->trueLabel(__('In the app'))
                    ->falseLabel(__('At the desk')),
                Tables::dateRange('starts', 'starts_on', __('Starts')),
                Tables::dateRange('sold', 'created_at', __('Sold'), isMoment: true),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * The packs the staff member may see: at their branches, and only their
     * own for a trainer.
     *
     * @return Builder<TrainingPack>
     */
    public static function getEloquentQuery(): Builder
    {
        return TrainingPack::query()->withSessionCounts()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getRelations(): array
    {
        return [
            SessionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTrainingPacks::route('/'),
            'view' => ViewTrainingPack::route('/{record}'),
        ];
    }

    public static function cancelAction(): Action
    {
        return Action::make('cancel')->label(__('Cancel training'))
            ->icon(Heroicon::OutlinedXCircle)
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('Nothing more is owed on it and no more sessions are booked. Money paid can then be refunded.'))
            ->visible(fn (TrainingPack $record): bool => $record->cancelled_at === null && Gate::allows('cancel', $record))
            ->schema([
                Textarea::make('reason')->label(__('Reason'))->required()->maxLength(500)->placeholder(__('The member moved away')),
            ])
            ->action(function (array $data, TrainingPack $record, Action $action): void {
                try {
                    $record->cancel(app(CurrentStaff::class)->get(), (string) $data['reason']);
                } catch (TrainingRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Training cancelled.'))->send();
            });
    }

    /**
     * Trainers see the training they give, never what it costs or what is owed.
     */
    private static function seesMoney(): bool
    {
        return ! self::isTrainer();
    }

    private static function isTrainer(): bool
    {
        $currentStaff = app(CurrentStaff::class);

        return $currentStaff->has() && $currentStaff->get()->role === StaffRole::Trainer;
    }

    /**
     * What is paid and owed on the pack, from Billing.
     */
    private static function balanceOf(TrainingPack $pack): MembershipBalance
    {
        if (! $pack->relationLoaded('balance')) {
            $pack->setRelation('balance', Payment::balanceOf($pack));
        }

        /** @var MembershipBalance */
        return $pack->getRelation('balance');
    }

    /**
     * The balance of a pack in the list, from one query for the page.
     */
    private static function pageBalanceOf(TrainingPack $pack, HasTable $livewire): MembershipBalance
    {
        $packs = array_values(array_filter(Tables::pageRecords($livewire), fn ($record): bool => $record instanceof TrainingPack));
        $key = implode(',', array_map(fn (TrainingPack $pack): int => $pack->id, $packs));

        if (self::$page === null || self::$page['key'] !== $key) {
            self::$page = ['key' => $key, 'balances' => Payment::balancesOfTraining($packs)];
        }

        return self::$page['balances'][$pack->id] ?? self::balanceOf($pack);
    }

    private static function statusOf(TrainingPack $pack): TrainingPackStatus
    {
        return $pack->statusOn(self::today());
    }

    /**
     * Narrow to the packs with the status on the gym's today, as
     * TrainingPack::statusOn() works it out.
     *
     * @param  Builder<TrainingPack>  $query
     * @return Builder<TrainingPack>
     */
    private static function withStatus(Builder $query, ?string $status): Builder
    {
        $today = self::today()->toDateString();
        $used = '(SELECT COUNT(*) FROM training_sessions WHERE training_sessions.training_pack_id = training_packs.id AND training_sessions.status IN (?, ?))';
        $open = fn (Builder $query): Builder => $query->whereNull('cancelled_at')->whereRaw("{$used} < training_packs.sessions_count", TrainingSessionStatus::using());

        return match (TrainingPackStatus::tryFrom((string) $status)) {
            null => $query,
            TrainingPackStatus::Cancelled => $query->whereNotNull('cancelled_at'),
            TrainingPackStatus::UsedUp => $query->whereNull('cancelled_at')->whereRaw("{$used} >= training_packs.sessions_count", TrainingSessionStatus::using()),
            TrainingPackStatus::Upcoming => $open($query)->where('starts_on', '>', $today),
            TrainingPackStatus::Expired => $open($query)->where('ends_on', '<', $today),
            TrainingPackStatus::Active => $open($query)->where('starts_on', '<=', $today)->where('ends_on', '>=', $today),
        };
    }

    /**
     * Narrow to active packs with one session or fewer left to book, or
     * ending within a week, for the desk to follow up (ADR 0059).
     *
     * @param  Builder<TrainingPack>  $query
     * @return Builder<TrainingPack>
     */
    private static function runningLow(Builder $query): Builder
    {
        $today = self::today();
        $taken = '(SELECT COUNT(*) FROM training_sessions WHERE training_sessions.training_pack_id = training_packs.id AND training_sessions.status IN (?, ?, ?, ?))';
        $takingStatuses = [...TrainingSessionStatus::using(), ...TrainingSessionStatus::holding()];

        return self::withStatus($query, TrainingPackStatus::Active->value)
            ->where(fn (Builder $query): Builder => $query
                ->whereRaw("training_packs.sessions_count - {$taken} <= 1", $takingStatuses)
                ->orWhere('ends_on', '<=', $today->addDays(7)->toDateString()));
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

    private static function gymTimezone(): string
    {
        return app(CurrentOrganization::class)->get()->timezone;
    }
}
