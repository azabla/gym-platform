<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\CashHandovers;

use App\Domains\Billing\Enums\CashHandoverKind;
use App\Domains\Billing\Enums\CashHandoverStatus;
use App\Domains\Billing\Exceptions\CashHandoverRefused;
use App\Domains\Billing\Models\CashCount;
use App\Domains\Billing\Models\CashHandover;
use App\Domains\Billing\Receipts\CashHandoverSlip;
use App\Domains\Billing\Receipts\ExpenseReceipt;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Exceptions\InvalidMoneyAmount;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\CashHandovers\Pages\ListCashHandovers;
use App\Filament\Staff\Resources\Concerns\ShowsGymTime;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use App\Rules\ValidMoneyAmount;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use UnitEnum;

/**
 * Cash handed over from a drawer or banked (ADR 0070): who gave it, where,
 * how much, to whom or to which bank deposit, and where it stands. The
 * person handed cash confirms it here; the giver, an owner or a manager
 * cancels one until it is confirmed or counted.
 */
class CashHandoverResource extends Resource
{
    use ShowsGymTime, TranslatesItsLabels;

    protected static ?string $model = CashHandover::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?string $pluralModelLabel = 'handovers';

    public static function getNavigationLabel(): string
    {
        return __('Handovers');
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedArrowsRightLeft, __('No handovers'), __('Cash handed from a drawer to an owner, manager or accountant, or banked, shows here.'))
            ->defaultSort('handed_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['staff.user', 'toStaff.user', 'branch']))
            ->columns([
                TextColumn::make('handed_at')->label(__('When'))->formatStateUsing(Dates::asDateTime(self::gymTimezone()))->sortable(),
                TextColumn::make('staff.user.name')->label(__('From'))->weight('semibold'),
                TextColumn::make('branch.name')->label(__('Branch'))->badge()->color('gray'),
                Tables::money('amount', fn (CashHandover $record): Money => $record->amount, __('Amount')),
                TextColumn::make('to')->label(__('To'))
                    ->state(fn (CashHandover $record): string => $record->kind === CashHandoverKind::Banked
                        ? __('Bank, reference :reference', ['reference' => (string) $record->bank_reference])
                        : (string) $record->toStaff?->user?->name),
                Tables::badge('status')->state(fn (CashHandover $record): CashHandoverStatus => $record->status()),
                IconColumn::make('flagged_unconfirmed_at')->label(__('Flagged'))->boolean()
                    ->state(fn (CashHandover $record): bool => $record->flagged_unconfirmed_at !== null)
                    ->trueIcon(Heroicon::OutlinedFlag)->trueColor('danger')->falseIcon(null)->toggleable(),
                TextColumn::make('note')->label(__('Note'))->placeholder(__('None'))->wrap()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->native(false)
                    ->options(Badges::options(CashHandoverStatus::class))
                    ->query(fn (Builder $query, array $data): Builder => match (CashHandoverStatus::tryFrom((string) ($data['value'] ?? ''))) {
                        CashHandoverStatus::Waiting => $query->where('kind', CashHandoverKind::ToStaff)->whereNull('confirmed_at')->whereNull('cancelled_at'),
                        CashHandoverStatus::Confirmed => $query->whereNotNull('confirmed_at'),
                        CashHandoverStatus::Banked => $query->where('kind', CashHandoverKind::Banked)->whereNull('cancelled_at'),
                        CashHandoverStatus::Cancelled => $query->whereNotNull('cancelled_at'),
                        null => $query,
                    }),
                SelectFilter::make('branch')->label(__('Branch'))->native(false)
                    ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('branch_id', (int) $data['value']) : $query),
                SelectFilter::make('from')->label(__('From'))->native(false)
                    ->options(fn (): array => self::staffOptions())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('staff_id', (int) $data['value']) : $query),
                SelectFilter::make('to')->label(__('To'))->native(false)
                    ->options(fn (): array => self::staffOptions())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('to_staff_id', (int) $data['value']) : $query),
                Tables::dateRange('handed_at', 'handed_at', __('When'), isMoment: true),
            ])
            ->recordActions([
                self::confirmAction(),
                Action::make('slip')->label(__('View slip'))->icon(Heroicon::OutlinedDocument)->color('gray')
                    ->visible(fn (CashHandover $record): bool => $record->slip_path !== null)
                    ->url(fn (CashHandover $record): ?string => app(CashHandoverSlip::class)->urlFor($record), shouldOpenInNewTab: true),
                self::cancelAction(),
            ]);
    }

    /**
     * @return Builder<CashHandover>
     */
    public static function getEloquentQuery(): Builder
    {
        return CashHandover::query()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCashHandovers::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Hand cash from the staff member's own drawer to a person, or bank it.
     */
    public static function handOverAction(): Action
    {
        return Action::make('handOver')
            ->label(__('Hand over cash'))
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('gray')
            ->visible(fn (): bool => Gate::allows('create', CashHandover::class))
            ->modalIcon(Heroicon::OutlinedArrowsRightLeft)
            ->modalHeading(__('Hand over cash'))
            ->modalDescription(__('Cash out of your drawer, handed to an owner, manager or accountant, or banked. It comes off your next cash count at the branch.'))
            ->modalSubmitActionLabel(__('Hand over'))
            ->fillForm(fn (): array => ['kind' => CashHandoverKind::ToStaff->value, 'branch_id' => self::defaultBranch()])
            ->schema([
                Select::make('branch_id')->label(__('Branch'))->native(false)->required()->live()
                    ->options(fn (): array => self::me()->branchesWorkedAt()->pluck('name', 'id')->all()),
                TextInput::make('amount')->label(__('Amount'))->prefix('ETB')->placeholder('3,000')->required()->live(onBlur: true)->rules([new ValidMoneyAmount])
                    ->helperText(fn (Get $get): ?string => self::drawerLineOf($get)),
                Radio::make('kind')->label(__('To'))->required()->live()
                    ->options([CashHandoverKind::ToStaff->value => __('A person'), CashHandoverKind::Banked->value => __('The bank')]),
                Select::make('to_staff_id')->label(__('Handed to'))->native(false)
                    ->options(fn (): array => self::receivers())
                    ->required(fn (Get $get): bool => $get('kind') === CashHandoverKind::ToStaff->value)
                    ->visible(fn (Get $get): bool => $get('kind') === CashHandoverKind::ToStaff->value),
                TextInput::make('bank_reference')->label(__('Bank reference'))->placeholder('FT26350ABCDE')->maxLength(100)
                    ->required(fn (Get $get): bool => $get('kind') === CashHandoverKind::Banked->value)
                    ->visible(fn (Get $get): bool => $get('kind') === CashHandoverKind::Banked->value),
                FileUpload::make('slip')->label(__('Deposit slip'))
                    ->acceptedFileTypes(array_keys(ExpenseReceipt::TYPES))
                    ->maxSize(intdiv(ExpenseReceipt::MAX_BYTES, 1024))
                    ->storeFiles(false)
                    ->helperText(__('Optional: a photo or PDF, up to 5 MB.'))
                    ->visible(fn (Get $get): bool => $get('kind') === CashHandoverKind::Banked->value),
                Textarea::make('note')->label(__('Note'))->rows(2)->maxLength(1000),
            ])
            ->action(function (array $data, Action $action): void {
                $branch = Branch::query()->findOrFail((int) $data['branch_id']);
                $amount = Money::of((string) $data['amount']);
                $note = filled($data['note'] ?? null) ? (string) $data['note'] : null;

                try {
                    $handover = $data['kind'] === CashHandoverKind::Banked->value
                        ? CashHandover::bank(self::me(), $branch, $amount, (string) $data['bank_reference'], $note)
                        : CashHandover::handTo(self::me(), $branch, $amount, Staff::query()->findOrFail((int) $data['to_staff_id']), $note);

                    if (($data['slip'] ?? null) instanceof TemporaryUploadedFile) {
                        app(CashHandoverSlip::class)->attach($handover, (string) file_get_contents($data['slip']->getRealPath()));
                    }
                } catch (CashHandoverRefused $refused) {
                    Refusals::halt($action, $refused);
                }

                Notification::make()->success()->title(__('Handed over: :amount.', ['amount' => $amount->format()]))->send();
            });
    }

    public static function confirmAction(): Action
    {
        return Action::make('confirm')
            ->label(__('Confirm I got it'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (CashHandover $record): bool => $record->status() === CashHandoverStatus::Waiting && Gate::allows('confirm', $record))
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedCheckCircle)
            ->modalHeading(fn (CashHandover $record): string => __('Got :amount from :from?', ['amount' => $record->amount->format(), 'from' => (string) $record->staff->user?->name]))
            ->action(function (CashHandover $record, Action $action): void {
                try {
                    $record->confirm(self::me());
                } catch (CashHandoverRefused $refused) {
                    Refusals::halt($action, $refused);
                }

                Notification::make()->success()->title(__('Confirmed.'))->send();
            });
    }

    public static function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label(__('Cancel'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (CashHandover $record): bool => $record->cancelled_at === null && $record->confirmed_at === null && $record->cash_count_id === null && Gate::allows('cancel', $record))
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->modalHeading(__('Cancel this handover?'))
            ->modalDescription(__('It no longer comes off the cash count. The money log keeps it, flagged.'))
            ->schema([Textarea::make('reason')->label(__('Why'))->required()->maxLength(500)])
            ->action(function (CashHandover $record, array $data, Action $action): void {
                try {
                    $record->cancel(self::me(), (string) $data['reason']);
                } catch (CashHandoverRefused $refused) {
                    Refusals::halt($action, $refused);
                }

                Notification::make()->success()->title(__('Handover cancelled.'))->send();
            });
    }

    private static function me(): Staff
    {
        return app(CurrentStaff::class)->get();
    }

    private static function defaultBranch(): ?int
    {
        $branches = self::me()->branchesWorkedAt();

        return $branches->count() === 1 ? (int) $branches->first()?->getKey() : null;
    }

    /**
     * The owners, managers and accountants cash can be handed to, but not oneself.
     *
     * @return array<int, string>
     */
    private static function receivers(): array
    {
        return Staff::query()
            ->whereIn('role', CashHandover::ROLES_THAT_RECEIVE)
            ->whereKeyNot(self::me()->getKey())
            ->with('user')
            ->get()
            ->mapWithKeys(fn (Staff $staff): array => [(int) $staff->getKey() => (string) $staff->user?->name])
            ->sort()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function staffOptions(): array
    {
        return Staff::query()->withTrashed()->with('user')->get()
            ->mapWithKeys(fn (Staff $staff): array => [(int) $staff->getKey() => (string) $staff->user?->name])
            ->sort()
            ->all();
    }

    /**
     * "Your drawer at Main should hold 2,300.00 ETB now.", with a warning
     * when the amount is more.
     */
    private static function drawerLineOf(Get $get): ?string
    {
        $branch = is_numeric($get('branch_id')) ? Branch::query()->find((int) $get('branch_id')) : null;

        if ($branch === null) {
            return null;
        }

        $holds = CashCount::expectedFor(self::me(), $branch);
        $line = __('Your drawer at :branch should hold :amount now.', ['branch' => $branch->name, 'amount' => $holds->format()]);

        try {
            $amount = Money::of((string) $get('amount'));
        } catch (InvalidMoneyAmount) {
            return $line;
        }

        return $amount->isGreaterThan($holds) ? $line.' '.__('This is more than that; the count will show it short.') : $line;
    }
}
