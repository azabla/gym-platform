<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Enums\BankFileStatus;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\BankFile;
use App\Domains\Payroll\Models\BankFileLine;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\Months;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use App\Reports\BankFileReport;
use App\Reports\Csv;
use App\Reports\Excel;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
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
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The files made to pay staff through their banks (ADR 0086): download each
 * and give it to the bank, then say it was paid, or cancel it.
 */
class BankFiles extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Bank files';

    protected static ?string $slug = 'staff-pay/files';

    protected ?string $subheading = 'Made from a month\'s approved pay, one for each bank. Nobody in an open file can be paid another way.';

    public static function canAccess(): bool
    {
        return Gate::allows('makeBankFile', BankFile::class);
    }

    /**
     * Whether there is any for the staff member to see.
     */
    public static function exist(): bool
    {
        return self::canAccess() && BankFile::query()->seenBy(app(CurrentStaff::class)->get())->exists();
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [StaffPay::getUrl() => __('Staff pay'), __('Bank files')];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedDocumentText, __('No bank files yet'), __('Make them on Staff pay, once a month is approved.'))
            ->query(fn (): Builder => BankFile::query()->seenBy(app(CurrentStaff::class)->get()))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['lines', 'madeBy.user'])->orderByDesc('id'))
            ->columns([
                TextColumn::make('bank')->label(__('Bank'))
                    ->weight(FontWeight::SemiBold)
                    ->state(fn (BankFile $record): string => $record->bankName())
                    ->description(fn (BankFile $record): string => Dates::month($record->month)),
                TextColumn::make('people')->label(__('People'))
                    ->state(fn (BankFile $record): int => $record->lines->count())
                    ->description(function (BankFile $record): ?string {
                        $notPaid = $record->status() === BankFileStatus::Paid ? $record->lines->whereNotNull('released_at')->count() : 0;

                        return $notPaid > 0 ? trans_choice('{1} 1 not paid by it|[2,*] :count not paid by it', $notPaid) : null;
                    })
                    ->alignEnd(),
                Tables::money('total', fn (BankFile $record): Money => $record->total(), __('Total'))
                    ->weight(FontWeight::Bold),
                TextColumn::make('created_at')->label(__('Made'))
                    ->formatStateUsing(fn (BankFile $record): string => Dates::asDateTime(app(CurrentOrganization::class)->get()->timezone)($record->created_at))
                    ->description(fn (BankFile $record): string => (string) $record->madeBy->user?->name),
                Tables::badge('status', __('Status'))
                    ->state(fn (BankFile $record): BankFileStatus => $record->status()),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options(Badges::options(BankFileStatus::class))
                    ->query(fn (Builder $query, array $data): Builder => match (BankFileStatus::tryFrom((string) ($data['value'] ?? ''))) {
                        BankFileStatus::Open => $query->whereNull('paid_at')->whereNull('cancelled_at'),
                        BankFileStatus::Paid => $query->whereNotNull('paid_at'),
                        BankFileStatus::Cancelled => $query->whereNotNull('cancelled_at'),
                        null => $query,
                    }),
                SelectFilter::make('month')->label(__('Month'))
                    ->native(false)
                    ->options(fn (): array => Months::options(app(CurrentOrganization::class)->get()->today()))
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('month', $data['value'].'-01') : $query),
                SelectFilter::make('bank')->label(__('Bank'))
                    ->native(false)
                    ->options(collect(Bank::cases())->mapWithKeys(fn (Bank $bank): array => [$bank->value => __($bank->label())])->all()),
            ])
            ->recordActions([
                $this->markPaidAction(),
                Action::make('excel')->label(__('Download Excel'))
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->visible(fn (BankFile $record): bool => $record->status() === BankFileStatus::Open)
                    ->action(fn (BankFile $record, Action $action): StreamedResponse => $this->download($record, $action, fn (BankFileReport $report): StreamedResponse => Excel::download($report, ['Amount']))),
                ActionGroup::make([
                    $this->peopleAction(),
                    Action::make('csv')->label(__('Download CSV'))
                        ->icon(Heroicon::OutlinedArrowDownTray)
                        ->color('gray')
                        ->requiresConfirmation()
                        ->modalIcon(Heroicon::OutlinedExclamationTriangle)
                        ->modalDescription(__('For a bank that asks for CSV. Don\'t open and save it in Excel first: Excel shortens long account numbers in a CSV file.'))
                        ->visible(fn (BankFile $record): bool => $record->status() === BankFileStatus::Open)
                        ->action(fn (BankFile $record, Action $action): StreamedResponse => $this->download($record, $action, Csv::download(...))),
                    $this->cancelAction(),
                ]),
            ]);
    }

    /**
     * Once the bank paid it: one date and transaction number for everyone,
     * leaving out whoever's transfer failed.
     */
    private function markPaidAction(): Action
    {
        return Action::make('markFilePaid')->label(__('Mark file paid'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->modalIcon(Heroicon::OutlinedBanknotes)
            ->modalWidth(Width::Large)
            ->modalHeading(fn (BankFile $record): string => __(':bank, :month', ['bank' => $record->bankName(), 'month' => Dates::month($record->month)]))
            ->modalDescription(__('Once the bank paid it. Everyone ticked is marked paid by bank transfer and told, and their pay is recorded as Salaries expenses without their names.'))
            ->visible(fn (BankFile $record): bool => $record->status() === BankFileStatus::Open)
            ->fillForm(fn (BankFile $record): array => [
                'paid' => $record->lines->modelKeys(),
                'paid_on' => app(CurrentOrganization::class)->get()->today()->toDateString(),
            ])
            ->schema(fn (BankFile $record): array => [
                DatePicker::make('paid_on')->hint(Dates::otherCalendarHint())->live()
                    ->label(__('Paid on'))
                    ->required()
                    ->native(false)
                    ->displayFormat('j M Y')
                    ->maxDate(app(CurrentOrganization::class)->get()->today()->toDateString()),
                TextInput::make('reference')->label(__('Transaction number'))
                    ->placeholder(__('From the SMS or the bank slip, such as CJ12ABC34D'))
                    ->prefixIcon(Heroicon::OutlinedHashtag)
                    ->maxLength(100),
                CheckboxList::make('paid')->label(__('Who the bank paid'))
                    ->helperText(__('Untick anyone whose transfer failed. They stay unpaid, and can go in the next file.'))
                    ->options($record->lines()->with(['pay.staff.user', 'file'])->get()->mapWithKeys(fn (BankFileLine $line): array => [$line->id => self::describe($line)])->all())
                    ->bulkToggleable(),
            ])
            ->modalSubmitActionLabel(__('Mark paid'))
            ->action(function (array $data, BankFile $record, Action $action): void {
                $paid = array_map(intval(...), (array) ($data['paid'] ?? []));
                $failed = array_values(array_map(intval(...), array_diff($record->lines->modelKeys(), $paid)));
                $this->try($action, $record, fn () => $record->markPaid(CarbonImmutable::parse((string) $data['paid_on']), filled($data['reference'] ?? null) ? (string) $data['reference'] : null, $failed, app(CurrentStaff::class)->get()));
                Notification::make()->success()->title(trans_choice('{1} Marked paid: 1 person.|[2,*] Marked paid: :count people.', count($paid)))->send();
            });
    }

    /**
     * Who is in the file, with the last digits of each account.
     */
    private function peopleAction(): Action
    {
        return Action::make('people')->label(__('Who is in it'))
            ->icon(Heroicon::OutlinedUsers)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedUsers)
            ->modalWidth(Width::Large)
            ->modalHeading(fn (BankFile $record): string => __(':bank, :month', ['bank' => $record->bankName(), 'month' => Dates::month($record->month)]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema(fn (BankFile $record): array => [
                TextEntry::make('people')->label(__('People'))
                    ->state($record->lines()->with(['pay.staff.user', 'file'])->get()->map(self::describe(...))->all())
                    ->listWithLineBreaks()
                    ->bulleted(),
            ]);
    }

    /**
     * "Hana Girma: 8,000.00 ETB to the account ending 6789", and whether the
     * file didn't pay them after all.
     */
    private static function describe(BankFileLine $line): string
    {
        $notPaid = $line->released_at !== null && $line->file->status() === BankFileStatus::Paid;

        return __(':name: :amount to the account ending :last_four', ['name' => (string) $line->pay->staff->user?->name, 'amount' => $line->amount->format(), 'last_four' => $line->last_four]).($notPaid ? ' · '.__('not paid by it') : '');
    }

    private function cancelAction(): Action
    {
        return Action::make('cancelFile')->label(__('Cancel file'))
            ->icon(Heroicon::OutlinedXMark)
            ->color('danger')
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedXMark)
            ->modalDescription(__('Only if the bank didn\'t get it. The people in it can then be paid another way, or go in a new file.'))
            ->visible(fn (BankFile $record): bool => $record->status() === BankFileStatus::Open)
            ->action(function (BankFile $record, Action $action): void {
                $this->try($action, $record, fn () => $record->cancel(app(CurrentStaff::class)->get()));
                Notification::make()->success()->title(__('Cancelled.'))->send();
            });
    }

    /**
     * @param  Closure(BankFileReport): StreamedResponse  $write
     */
    private function download(BankFile $file, Action $action, Closure $write): StreamedResponse
    {
        $this->try($action, $file, fn () => $file->recordDownload(app(CurrentStaff::class)->get()));

        return $write(new BankFileReport(app(CurrentOrganization::class)->get(), $file));
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function try(Action $action, BankFile $file, Closure $change): void
    {
        Gate::authorize('useBankFile', $file);

        try {
            $change();
        } catch (PayRefused $refusal) {
            $this->flushCachedTableRecords();
            Refusals::halt($action, $refusal);
        }

        $this->flushCachedTableRecords();
    }
}
