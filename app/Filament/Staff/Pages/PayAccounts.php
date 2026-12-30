<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\PayAccountStatus;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayAccount;
use App\Filament\Staff\Actions\EnterPayAccountAction;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;

/**
 * The bank account each staff member is paid to (ADR 0086), for those who
 * see their pay. Owners confirm what others entered, with the account in use
 * beside the new one.
 */
class PayAccounts extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    /**
     * From the address, so a message can open it filtered.
     *
     * @var array<string, mixed>|null
     */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    /** The filter's value for people with no account at all. */
    private const NONE = 'none';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Bank accounts';

    protected static ?string $slug = 'staff-pay/accounts';

    protected ?string $subheading = 'Where each person\'s pay is sent. Staff enter their own under My pay, and an owner confirms it.';

    /**
     * The accounts of the people on the page, looked up once.
     *
     * @var array<int, array<string, PayAccount>>
     */
    private array $accounts = [];

    public static function canAccess(): bool
    {
        return Gate::allows('seePay', PayAccount::class);
    }

    /**
     * How many wait for an owner, among the people the staff member sees.
     */
    public static function waiting(): int
    {
        return PayAccount::query()->where('status', PayAccountStatus::Waiting)->whereIn('staff_id', self::people()->select('staff.id'))->count();
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [StaffPay::getUrl() => __('Staff pay'), __('Bank accounts')];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedBuildingLibrary, __('Nobody to show'), __('Staff show here with the account they are paid to.'))
            ->query(fn (): Builder => self::people())
            ->columns([
                TextColumn::make('user.name')->label(__('Staff member'))
                    ->weight(FontWeight::SemiBold)
                    ->searchable()
                    ->description(fn (Staff $record): string => $record->trashed() ? __('Archived') : Badges::label($record->role)),
                $this->accountColumn('in_use', __('Pay goes to'), PayAccountStatus::InUse),
                $this->accountColumn('waiting', __('Waiting to be confirmed'), PayAccountStatus::Waiting)->color('warning'),
                TextColumn::make('entered')->label(__('Entered'))
                    ->state(fn (Staff $record): ?string => ($account = $this->accountOf($record, PayAccountStatus::Waiting)) === null ? null : __('By :name, :when', [
                        'name' => (string) $account->enteredBy->user?->name,
                        'when' => Dates::asDateTime(app(CurrentOrganization::class)->get()->timezone)($account->created_at),
                    ]))
                    ->placeholder('–')
                    ->wrap()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('account')->label(__('Bank account'))
                    ->native(false)
                    ->options([...Badges::options(PayAccountStatus::class), self::NONE => __('None yet')])
                    ->query(fn (Builder $query, array $data): Builder => match (true) {
                        ($data['value'] ?? null) === self::NONE => $query->whereNotIn('staff.id', PayAccount::query()->whereNot('status', PayAccountStatus::Refused)->select('staff_id')),
                        filled($data['value'] ?? null) => $query->whereIn('staff.id', PayAccount::query()->where('status', (string) $data['value'])->select('staff_id')),
                        default => $query,
                    }),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                    ->query(function (Builder $query, array $data): void {
                        /** @var Builder<Staff> $query */
                        $query->atAnyOfBranches(filled($data['value'] ?? null) ? [(int) $data['value']] : null);
                    }),
            ])
            ->recordActions([
                $this->confirmAction(),
                $this->refuseAction(),
                ActionGroup::make([
                    EnterPayAccountAction::make()->after(fn () => $this->forget()),
                    $this->removeAction(),
                ]),
            ]);
    }

    private function accountColumn(string $name, string $label, PayAccountStatus $status): TextColumn
    {
        return TextColumn::make($name)->label($label)
            ->state(fn (Staff $record): ?string => $this->accountOf($record, $status)?->number)
            ->description(fn (Staff $record): ?string => ($account = $this->accountOf($record, $status)) === null ? null : "{$account->bankName()} · {$account->holder_name}")
            ->fontFamily('mono')
            ->placeholder('–')
            ->wrap();
    }

    private function confirmAction(): Action
    {
        return Action::make('confirm')->label(__('Confirm'))
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->modalIcon(Heroicon::OutlinedBuildingLibrary)
            ->requiresConfirmation()
            ->modalHeading(fn (Staff $record): string => __('Pay :name to this account?', ['name' => (string) $record->user?->name]))
            ->modalDescription(fn (Staff $record): string => $this->whatConfirmingDoes($record))
            ->visible(fn (Staff $record): bool => $this->isToAnswer($record))
            // The one the owner was shown, so another entered since is not confirmed unseen.
            ->fillForm(fn (Staff $record): array => ['account' => $this->accountOf($record, PayAccountStatus::Waiting)?->id])
            ->schema([Hidden::make('account')])
            ->action(fn (array $data, Action $action) => $this->answer($action, $data['account'], fn (PayAccount $account) => $account->confirm(app(CurrentStaff::class)->get()), __('Confirmed.')));
    }

    private function refuseAction(): Action
    {
        return Action::make('refuse')->label(__('Refuse'))
            ->icon(Heroicon::OutlinedXMark)
            ->color('danger')
            ->modalIcon(Heroicon::OutlinedXMark)
            ->modalWidth(Width::Medium)
            ->modalDescription(__('They are told, and read why under My pay. The account in use stays.'))
            ->visible(fn (Staff $record): bool => $this->isToAnswer($record))
            ->fillForm(fn (Staff $record): array => ['account' => $this->accountOf($record, PayAccountStatus::Waiting)?->id])
            ->schema([
                Hidden::make('account'),
                Textarea::make('reason')->label(__('Reason'))->required()->maxLength(200)->rows(2)->placeholder(__('The name isn\'t theirs')),
            ])
            ->action(fn (array $data, Action $action) => $this->answer($action, $data['account'], fn (PayAccount $account) => $account->refuse(app(CurrentStaff::class)->get(), (string) $data['reason']), __('Refused.')));
    }

    private function removeAction(): Action
    {
        return Action::make('removeAccount')->label(__('Remove account'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('Bank files leave them out until another account is confirmed.'))
            ->visible(fn (Staff $record): bool => $this->accountOf($record, PayAccountStatus::InUse) !== null && Gate::allows('removePayAccount', [PayAccount::class, $record]))
            ->action(fn (Staff $record, Action $action) => $this->answer($action, $this->accountOf($record, PayAccountStatus::InUse)?->id, fn (PayAccount $account) => $account->remove(app(CurrentStaff::class)->get()), __('Removed.')));
    }

    /**
     * @param  Closure(PayAccount): mixed  $answer
     */
    private function answer(Action $action, mixed $accountId, Closure $answer, string $done): void
    {
        try {
            $answer(PayAccount::query()->find(is_numeric($accountId) ? (int) $accountId : 0) ?? throw PayRefused::accountChanged());
        } catch (PayRefused $refusal) {
            $this->forget();
            Refusals::halt($action, $refusal);
        }

        $this->forget();
        Notification::make()->success()->title($done)->send();
    }

    /**
     * "1000123456789 at Awash Bank, in the name of Hana Girma. Instead of …".
     */
    private function whatConfirmingDoes(Staff $person): string
    {
        $new = $this->accountOf($person, PayAccountStatus::Waiting);
        $old = $this->accountOf($person, PayAccountStatus::InUse);
        $describe = fn (PayAccount $account): string => __(':number at :bank, in the name of :holder.', ['number' => $account->number, 'bank' => $account->bankName(), 'holder' => $account->holder_name]);

        return implode(' ', array_filter([
            $new === null ? null : $describe($new),
            $old === null ? null : __('Now it goes to :account', ['account' => $describe($old)]),
            __('Ask them yourself if you are not sure they entered it.'),
        ]));
    }

    private function isToAnswer(Staff $person): bool
    {
        return $this->accountOf($person, PayAccountStatus::Waiting) !== null && Gate::allows('confirmPayAccount', PayAccount::class);
    }

    private function accountOf(Staff $person, PayAccountStatus $status): ?PayAccount
    {
        if (! array_key_exists($person->id, $this->accounts)) {
            $ids = array_map(fn (mixed $record): int => $record instanceof Staff ? $record->id : 0, Tables::pageRecords($this));
            $this->accounts += PayAccount::of(array_values(array_unique([...$ids, $person->id])));
        }

        return $this->accounts[$person->id][$status->value] ?? null;
    }

    private function forget(): void
    {
        $this->accounts = [];
        $this->flushCachedTableRecords();
    }

    /**
     * The people whose pay the staff member sees, with those who left since
     * the start of last month, as their last pay may still be sent.
     *
     * @return Builder<Staff>
     */
    private static function people(): Builder
    {
        $gym = app(CurrentOrganization::class)->get();

        return MonthPay::staffIn($gym, $gym->today()->startOfMonth()->subMonth(), app(CurrentStaff::class)->get());
    }
}
