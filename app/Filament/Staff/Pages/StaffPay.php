<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\SalariesElsewhere;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\ApprovePayAction;
use App\Filament\Staff\Actions\PaySettingsAction;
use App\Filament\Staff\Actions\SetPayAction;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\RepeatingExpenses\RepeatingExpenseResource;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\MonthOfPay;
use App\Filament\Staff\Support\Months;
use App\Filament\Staff\Support\PayText;
use App\Filament\Staff\Support\PayWarnings;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * What everyone is paid for a month (ADR 0080): what they earned, what is
 * taken off and what is still to look at. Owners and accountants prepare it;
 * owners approve it, one person or several at a time.
 */
class StaffPay extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    /** The status filter's value for people whose pay isn't set. */
    private const NOT_SET = 'not_set';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Staff pay';

    protected static ?string $slug = 'staff-pay';

    protected ?string $subheading = 'What each person earned in a month, from their salary, hours and sessions. Look at what is suggested, then an owner approves it.';

    private ?MonthOfPay $shown = null;

    public static function canAccess(): bool
    {
        return Gate::allows('seePay', MonthPay::class);
    }

    /**
     * @return array<string>
     */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteName(), StaffPayMonth::getRouteName()];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Callout::make(__('Salaries are also a repeating expense'))
                ->description(__('It records them by itself each month, so they would count twice. Stop it once you pay staff here.'))
                ->warning()
                ->visible(fn (): bool => SalariesElsewhere::repeatingIn($this->month()) > 0)
                ->footer([
                    Action::make('repeatingExpenses')->label(__('Repeating expenses'))
                        ->link()
                        ->url(RepeatingExpenseResource::getUrl()),
                ]),
            Section::make(fn (): string => Dates::month($this->month()))
                ->icon(Heroicon::OutlinedCalendarDays)
                ->schema([
                    Grid::make(['default' => 2, 'lg' => 5])->schema([
                        TextEntry::make('people')->label(__('People'))
                            ->state(fn (): int => $this->shown()->people->count()),
                        TextEntry::make('earned')->label(__('Earned'))
                            ->state(fn (): string => $this->shown()->total(fn (PaySheet $sheet): Money => $sheet->earned())->format()),
                        TextEntry::make('taken_off')->label(__('Deductions'))
                            ->state(fn (): string => $this->shown()->total(fn (PaySheet $sheet): Money => $sheet->takenOff())->format()),
                        TextEntry::make('net')->label(__('To pay'))
                            ->state(fn (): string => $this->shown()->total(fn (PaySheet $sheet): Money => $sheet->net())->format())
                            ->weight(FontWeight::Bold),
                        TextEntry::make('approved')->label(__('Approved'))
                            ->state(fn (): string => __(':count of :all', ['count' => $this->countOf(MonthPayStatus::Approved, MonthPayStatus::Paid), 'all' => $this->shown()->people->count()])),
                    ]),
                ]),
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            PaySettingsAction::make()->after(fn () => $this->forget()),
        ];
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedWallet, __('Nobody to show'), __('Staff show here with what they are paid for the month.'))
            ->query(fn (): Builder => Staff::query()->withTrashed()->whereKey([...$this->shown()->people->modelKeys(), ...$this->shown()->withoutPay->modelKeys()]))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user')->orderBy(User::query()->select('name')->whereColumn('users.id', 'staff.user_id')))
            ->recordUrl(fn (Staff $record): ?string => $this->sheetOf($record) === null ? null : StaffPayMonth::of($record, $this->month()))
            ->checkIfRecordIsSelectableUsing(fn (Staff $record): bool => $this->isToApprove($record))
            ->columns([
                TextColumn::make('user.name')->label(__('Staff member'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Staff $record): string => $record->trashed() ? __('Archived') : Badges::label($record->role)),
                TextColumn::make('pay')->label(__('Pay'))
                    ->state(fn (Staff $record): string => $this->payOf($record))
                    ->color(fn (Staff $record): string => $this->sheetOf($record) === null ? 'warning' : 'gray'),
                Tables::money('earned', fn (Staff $record): ?Money => $this->sheetOf($record)?->earned(), __('Earned'))->placeholder('–'),
                Tables::money('taken_off', fn (Staff $record): ?Money => $this->sheetOf($record)?->takenOff(), __('Deductions'))->placeholder('–'),
                Tables::money('net', fn (Staff $record): ?Money => $this->sheetOf($record)?->net(), __('To pay'))->placeholder('–')
                    ->weight(FontWeight::Bold),
                TextColumn::make('look_at')->label(__('To look at'))
                    ->state(fn (Staff $record): array => $this->toLookAt($record))
                    ->badge()
                    ->color('warning')
                    ->listWithLineBreaks()
                    ->placeholder('–'),
                Tables::badge('status', __('Status'))
                    ->state(fn (Staff $record): ?MonthPayStatus => $this->sheetOf($record)?->status)
                    ->placeholder('–'),
            ])
            ->filters([
                SelectFilter::make('month')->label(__('Month'))
                    ->native(false)
                    ->options(fn (): array => Months::options(self::today()))
                    ->default(self::today()->format('Y-m'))
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query): Builder => $query),
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options([...Badges::options(MonthPayStatus::class), self::NOT_SET => __('Pay not set')])
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->whereKey($this->idsWith((string) $data['value'])) : $query),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                    ->query(function (Builder $query, array $data): void {
                        /** @var Builder<Staff> $query */
                        $query->atAnyOfBranches(filled($data['value'] ?? null) ? [(int) $data['value']] : null);
                    }),
            ])
            ->recordActions([
                ApprovePayAction::make()
                    ->inMonth(fn (): CarbonImmutable => $this->month())
                    ->visible(fn (Staff $record): bool => $this->isToApprove($record))
                    ->after(fn () => $this->forget()),
                SetPayAction::make()
                    ->inMonth(fn (): CarbonImmutable => $this->month())
                    ->after(fn () => $this->forget()),
            ])
            ->toolbarActions([
                $this->approveSelectedAction(),
            ]);
    }

    private function approveSelectedAction(): BulkAction
    {
        return BulkAction::make('approveSelected')->label(__('Approve'))
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->modalIcon(Heroicon::OutlinedCheckBadge)
            ->modalHeading(__('Approve several people\'s pay'))
            ->modalDescription(fn (Collection $records): string => implode(' ', array_filter([
                trans_choice('{1} 1 person, :net to pay.|[2,*] :count people, :net to pay.', $records->count(), ['net' => $this->netOf(self::peopleIn($records))->format()]),
                ApprovePayAction::whatApprovingDoes($this->month()),
            ])))
            ->visible(fn (): bool => Gate::allows('approvePay', MonthPay::class))
            ->deselectRecordsAfterCompletion()
            ->fillForm(fn (Collection $records): array => ['seen' => self::peopleIn($records)->mapWithKeys(fn (Staff $person): array => [$person->id => $this->sheetOf($person)?->net()->minor])->all()])
            ->schema(fn (Collection $records): array => [
                Hidden::make('seen'),
                ...$this->calloutFor(self::peopleIn($records)),
            ])
            ->action(function (array $data, Collection $records): void {
                $refused = [];

                foreach (self::peopleIn($records) as $person) {
                    try {
                        MonthPay::approve($person, $this->month(), Money::ofMinor((int) ($data['seen'][$person->id] ?? 0)), false, app(CurrentStaff::class)->get());
                    } catch (PayRefused $refusal) {
                        $refused[] = $person->user?->name.': '.$refusal->getMessage();
                    }
                }

                $approved = $records->count() - count($refused);
                $this->forget();

                Notification::make()
                    ->status($refused === [] ? 'success' : 'warning')
                    ->title(trans_choice('{0} Nobody\'s pay was approved.|{1} 1 person\'s pay approved.|[2,*] :count people\'s pay approved.', $approved))
                    ->body($refused === [] ? null : e(implode(' ', $refused)))
                    ->send();
            });
    }

    /**
     * The people ticked.
     *
     * @param  Collection<int, Model>  $records
     * @return BaseCollection<int, Staff>
     */
    private static function peopleIn(Collection $records): BaseCollection
    {
        return $records->toBase()->filter(fn (Model $record): bool => $record instanceof Staff)->values();
    }

    /**
     * Whose pay still has something to look at, before it is approved with
     * the others'.
     *
     * @param  BaseCollection<int, Staff>  $people
     * @return list<Callout>
     */
    private function calloutFor(BaseCollection $people): array
    {
        $names = $people->filter(fn (Staff $person): bool => $this->toLookAt($person) !== [])
            ->map(fn (Staff $person): string => $person->user?->name.' ('.implode(', ', $this->toLookAt($person)).')');

        return $names->isEmpty() ? [] : [Callout::make(__('Still to look at'))->description($names->implode(', '))->warning()];
    }

    /**
     * @param  BaseCollection<int, Staff>  $people
     */
    private function netOf(BaseCollection $people): Money
    {
        return $people->reduce(fn (Money $sum, Staff $person): Money => $sum->add($this->sheetOf($person)?->net() ?? Money::zero()), Money::zero());
    }

    private function isToApprove(Staff $person): bool
    {
        $status = $this->sheetOf($person)?->status;

        return ($status === MonthPayStatus::Preparing || $status === MonthPayStatus::Waiting) && Gate::allows('approvePay', MonthPay::class);
    }

    private function payOf(Staff $person): string
    {
        $sheet = $this->sheetOf($person);

        return $sheet === null ? __('Not set') : PayText::terms($sheet->basis, $sheet->rate);
    }

    /**
     * @return list<string>
     */
    private function toLookAt(Staff $person): array
    {
        $sheet = $this->sheetOf($person);

        return $sheet === null || $sheet->status === MonthPayStatus::Approved || $sheet->status === MonthPayStatus::Paid
            ? []
            : PayWarnings::inShort($sheet, $this->shown()->paidElsewhere[$person->id] ?? null);
    }

    /**
     * The people whose pay stands so.
     *
     * @return list<int>
     */
    private function idsWith(string $status): array
    {
        if ($status === self::NOT_SET) {
            return array_values(array_map(intval(...), $this->shown()->withoutPay->modelKeys()));
        }

        return array_keys(array_filter($this->shown()->sheets, fn (PaySheet $sheet): bool => $sheet->status->value === $status));
    }

    private function countOf(MonthPayStatus ...$statuses): int
    {
        return count(array_filter($this->shown()->sheets, fn (PaySheet $sheet): bool => in_array($sheet->status, $statuses, true)));
    }

    private function sheetOf(Staff $person): ?PaySheet
    {
        return $this->shown()->sheets[$person->id] ?? null;
    }

    private function shown(): MonthOfPay
    {
        $month = $this->month();

        return $this->shown = $this->shown?->month->equalTo($month) === true ? $this->shown : MonthOfPay::of($month);
    }

    /**
     * Look the month up again, once something in it changed.
     */
    private function forget(): void
    {
        $this->shown = null;
    }

    private function month(): CarbonImmutable
    {
        return Months::chosen($this->tableFilters['month']['value'] ?? null, self::today());
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
