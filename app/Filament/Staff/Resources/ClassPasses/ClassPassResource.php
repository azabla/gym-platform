<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassPasses;

use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Enums\ClassPassStatus;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\ClassPasses\Pages\ListClassPasses;
use App\Filament\Staff\Resources\ClassPasses\Pages\ViewClassPass;
use App\Filament\Staff\Resources\Members\MemberResource;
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
 * Members' class passes (ADR 0057): each pass with its member, classes left,
 * dates, status and money. Staff limited to some branches see the passes
 * sold at theirs.
 */
class ClassPassResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = ClassPass::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Classes;

    protected static ?int $navigationSort = 4;

    /**
     * The current page's balances, keyed by pass id.
     *
     * @var array{key: string, balances: array<int, MembershipBalance>}|null
     */
    private static ?array $page = null;

    public static function getModelLabel(): string
    {
        return __('class pass');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Members\' passes');
    }

    public static function getNavigationLabel(): string
    {
        return __('Members\' passes');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('At a glance'))
                    ->icon(Heroicon::OutlinedSparkles)
                    ->schema([
                        Grid::make(['default' => 2, 'lg' => 5])->schema([
                            TextEntry::make('status')->label(__('Status'))
                                ->badge()
                                ->state(fn (ClassPass $record): ClassPassStatus => self::statusOf($record))
                                ->formatStateUsing(fn (ClassPassStatus $state): string => Badges::label($state))
                                ->color(fn (ClassPassStatus $state): string => Badges::color($state))
                                ->icon(fn (ClassPassStatus $state): ?Heroicon => Badges::icon($state)),
                            TextEntry::make('classes_left')->label(__('Classes left'))
                                ->state(fn (ClassPass $record): string => __(':left of :count', ['left' => $record->classesLeft(), 'count' => $record->classes_count]))
                                ->helperText(fn (ClassPass $record): ?string => $record->classesHeld() > 0 ? trans_choice('{1} 1 booked, still to come|[2,*] :count booked, still to come', $record->classesHeld()) : null)
                                ->weight(FontWeight::Bold)
                                ->color('info'),
                            TextEntry::make('price')->label(__('Price'))
                                ->state(fn (ClassPass $record): string => $record->price->format())
                                ->weight(FontWeight::Bold),
                            TextEntry::make('amount_paid')
                                ->label(__('Paid'))
                                ->state(fn (ClassPass $record): string => self::balanceOf($record)->amountPaid->format())
                                ->color('success')
                                ->weight(FontWeight::Bold),
                            TextEntry::make('balance_due')
                                ->label(__('Still owed'))
                                ->state(fn (ClassPass $record): string => self::balanceOf($record)->balanceDue->format())
                                ->color(fn (ClassPass $record): string => self::balanceOf($record)->balanceDue->isPositive() ? 'danger' : 'gray')
                                ->weight(FontWeight::Bold),
                        ]),
                    ]),
                Section::make(__('Class pass'))
                    ->icon(Heroicon::OutlinedTicket)
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('member.full_name')
                            ->label(__('Member'))
                            ->weight(FontWeight::SemiBold)
                            ->url(fn (ClassPass $record): ?string => MemberResource::canView($record->member) ? MemberResource::getUrl('view', ['record' => $record->member_id]) : null),
                        TextEntry::make('passType.name')->label(__('Class pass'))->badge()->color('primary'),
                        TextEntry::make('covers')->label(__('Covers'))
                            ->badge()
                            ->color('gray')
                            ->state(fn (ClassPass $record): array => $record->passType === null || $record->passType->covers_every_class
                                ? [__('Every class')]
                                : $record->passType->classTypes()->orderBy('name')->pluck('name')->all()),
                        TextEntry::make('classes_count')->label(__('Classes'))
                            ->formatStateUsing(fn (int $state): string => trans_choice('{1} 1 class|[2,*] :count classes', $state)),
                        TextEntry::make('starts_on')->label(__('Starts'))->formatStateUsing(Dates::asDate()),
                        TextEntry::make('ends_on')->label(__('Use by'))->formatStateUsing(Dates::asDate()),
                        TextEntry::make('branch.name')->label(__('Branch'))->badge()->color('gray'),
                        TextEntry::make('sold')
                            ->label(__('Sold'))
                            ->state(fn (ClassPass $record): string => ($record->sold_in_app ? __('In the app') : __('By :name', ['name' => (string) $record->soldBy?->user?->name]))
                                .($record->created_at === null ? '' : ', '.Dates::short($record->created_at->setTimezone(self::gymTimezone())))),
                        TextEntry::make('cancel_reason')
                            ->label(__('Why it was cancelled'))
                            ->visible(fn (ClassPass $record): bool => $record->cancelled_at !== null),
                    ]),
                AgreedParts::section(),
                ActivityHistory::section(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedTicket, __('No class passes here'), __('Sell a class pass from a member\'s page, or change the filters.'))
            ->defaultSort('starts_on', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['member', 'passType', 'branch']))
            ->searchPlaceholder(__('Member name'))
            ->columns([
                TextColumn::make('member.full_name')
                    ->label(__('Member'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (ClassPass $record): string => (string) $record->member?->phone)
                    ->searchable(),
                TextColumn::make('passType.name')->label(__('Class pass'))->badge()->color('primary'),
                Tables::badge('status')
                    ->state(fn (ClassPass $record): ClassPassStatus => self::statusOf($record)),
                TextColumn::make('classes_left')->label(__('Classes left'))
                    ->state(fn (ClassPass $record): string => __(':left of :count', ['left' => $record->classesLeft(), 'count' => $record->classes_count]))
                    ->badge()
                    ->color(fn (ClassPass $record): string => $record->classesLeft() === 0 ? 'gray' : 'info'),
                TextColumn::make('starts_on')->label(__('Starts'))->formatStateUsing(Dates::asDate())->sortable(),
                TextColumn::make('ends_on')->label(__('Use by'))->formatStateUsing(Dates::asDate())->sortable(),
                Tables::money('price', fn (ClassPass $record) => $record->price),
                Tables::money('balance_due', fn (ClassPass $record, HasTable $livewire) => self::pageBalanceOf($record, $livewire)->balanceDue, __('Owed'))
                    ->color(fn (ClassPass $record, HasTable $livewire): string => self::pageBalanceOf($record, $livewire)->balanceDue->isPositive() ? 'danger' : 'gray'),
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
                    ->options(Badges::options(ClassPassStatus::class))
                    ->query(fn (Builder $query, array $data): Builder => self::withStatus($query, $data['value'] ?? null)),
                Filter::make('running_low')->label(__('Running low or ending soon'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => self::runningLow($query)),
                SelectFilter::make('pass_type')->label(__('Class pass'))
                    ->native(false)
                    ->relationship('passType', 'name', fn (Builder $query): Builder => $query->withoutGlobalScope(SoftDeletingScope::class)),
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
     * The passes the staff member may see: at their branches.
     *
     * @return Builder<ClassPass>
     */
    public static function getEloquentQuery(): Builder
    {
        return ClassPass::query()->withClassCounts()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClassPasses::route('/'),
            'view' => ViewClassPass::route('/{record}'),
        ];
    }

    public static function cancelAction(): Action
    {
        return Action::make('cancel')->label(__('Cancel pass'))
            ->icon(Heroicon::OutlinedXCircle)
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('Nothing more is owed on it and it can no longer be used to book. Places already booked with it stay. Money paid can then be refunded.'))
            ->visible(fn (ClassPass $record): bool => $record->cancelled_at === null && Gate::allows('cancel', $record))
            ->schema([
                Textarea::make('reason')->label(__('Reason'))->required()->maxLength(500)->placeholder(__('The member moved away')),
            ])
            ->action(function (array $data, ClassPass $record, Action $action): void {
                try {
                    $record->cancel(app(CurrentStaff::class)->get(), (string) $data['reason']);
                } catch (ClassRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Class pass cancelled.'))->send();
            });
    }

    /**
     * What is paid and owed on the pass, from Billing.
     */
    private static function balanceOf(ClassPass $pass): MembershipBalance
    {
        if (! $pass->relationLoaded('balance')) {
            $pass->setRelation('balance', Payment::balanceOf($pass));
        }

        /** @var MembershipBalance */
        return $pass->getRelation('balance');
    }

    /**
     * The balance of a pass in the list, from one query for the page.
     */
    private static function pageBalanceOf(ClassPass $pass, HasTable $livewire): MembershipBalance
    {
        $passes = array_values(array_filter(Tables::pageRecords($livewire), fn ($record): bool => $record instanceof ClassPass));
        $key = implode(',', array_map(fn (ClassPass $pass): int => $pass->id, $passes));

        if (self::$page === null || self::$page['key'] !== $key) {
            self::$page = ['key' => $key, 'balances' => Payment::balancesOfClassPasses($passes)];
        }

        return self::$page['balances'][$pass->id] ?? self::balanceOf($pass);
    }

    private static function statusOf(ClassPass $pass): ClassPassStatus
    {
        return $pass->statusOn(self::today());
    }

    /**
     * Narrow to the passes with the status on the gym's today, as
     * ClassPass::statusOn() works it out.
     *
     * @param  Builder<ClassPass>  $query
     * @return Builder<ClassPass>
     */
    private static function withStatus(Builder $query, ?string $status): Builder
    {
        $today = self::today()->toDateString();
        $used = '(SELECT COUNT(*) FROM class_bookings WHERE class_bookings.class_pass_id = class_passes.id AND class_bookings.status IN (?, ?))';
        $usedStatuses = [ClassBookingStatus::Attended->value, ClassBookingStatus::NoShow->value];
        $open = fn (Builder $query): Builder => $query->whereNull('cancelled_at')->whereRaw("{$used} < class_passes.classes_count", $usedStatuses);

        return match (ClassPassStatus::tryFrom((string) $status)) {
            null => $query,
            ClassPassStatus::Cancelled => $query->whereNotNull('cancelled_at'),
            ClassPassStatus::UsedUp => $query->whereNull('cancelled_at')->whereRaw("{$used} >= class_passes.classes_count", $usedStatuses),
            ClassPassStatus::Expired => $open($query)->where('ends_on', '<', $today),
            ClassPassStatus::Active => $open($query)->where('ends_on', '>=', $today),
        };
    }

    /**
     * Narrow to active passes with one class or fewer left to book, or
     * ending within a week, for the desk to follow up (ADR 0059).
     *
     * @param  Builder<ClassPass>  $query
     * @return Builder<ClassPass>
     */
    private static function runningLow(Builder $query): Builder
    {
        $today = self::today();
        $taken = '(SELECT COUNT(*) FROM class_bookings WHERE class_bookings.class_pass_id = class_passes.id AND class_bookings.status IN (?, ?, ?))';
        $takingStatuses = [ClassBookingStatus::Attended->value, ClassBookingStatus::NoShow->value, ClassBookingStatus::Booked->value];

        return self::withStatus($query, ClassPassStatus::Active->value)
            ->where(fn (Builder $query): Builder => $query
                ->whereRaw("class_passes.classes_count - {$taken} <= 1", $takingStatuses)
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
