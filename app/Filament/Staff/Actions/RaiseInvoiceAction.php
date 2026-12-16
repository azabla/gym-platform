<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Models\Charge;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Invoices\InvoiceResource;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Raise an invoice to the member (ADR 0071): lines picked from the gym's
 * price list of charges or typed, with a running total, an optional due
 * date and a note. The member is told, and pays at the desk or in the app.
 */
class RaiseInvoiceAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'raiseInvoice';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Raise invoice'))
            ->icon(Heroicon::OutlinedDocumentText)
            ->modalIcon(Heroicon::OutlinedDocumentText)
            ->modalWidth(Width::FourExtraLarge)
            ->color('gray')
            ->modalDescription(fn (Member $record): string => __('Charge :name for anything else: a locker, a towel, a lost key. They are told, and pay at the desk or in the app.', ['name' => $record->full_name]))
            ->visible(fn (Member $record): bool => Gate::allows('create', Invoice::class) && ! $record->trashed())
            ->schema(fn (Member $record): array => [
                Section::make(__('What it is for'))
                    ->description(__('Pick a charge from the price list, or type what it is for and its price.'))
                    ->icon(Heroicon::OutlinedListBullet)
                    ->schema([
                        Repeater::make('lines')
                            ->hiddenLabel()
                            ->addActionLabel(__('Add a line'))
                            ->columns(['default' => 1, 'md' => 4])
                            ->minItems(1)
                            ->maxItems(20)
                            ->defaultItems(1)
                            ->reorderable(false)
                            ->live()
                            ->schema([
                                Select::make('charge_id')->label(__('From the price list'))
                                    ->native(false)
                                    ->placeholder(__('Typed'))
                                    ->options(fn (): array => Charge::query()->orderBy('name')->get()
                                        ->mapWithKeys(fn (Charge $charge): array => [$charge->id => "{$charge->name} ({$charge->price->format()})"])
                                        ->all())
                                    ->live()
                                    ->afterStateUpdated(function (mixed $state, Set $set): void {
                                        $charge = is_numeric($state) ? Charge::query()->find((int) $state) : null;

                                        if ($charge !== null) {
                                            $set('description', $charge->name);
                                            $set('unit_price', $charge->price->toDecimal());
                                        }
                                    }),
                                TextInput::make('description')->label(__('What it is for'))
                                    ->required()
                                    ->maxLength(200)
                                    ->placeholder(__('Locker for a month')),
                                TextInput::make('quantity')->label(__('Quantity'))
                                    ->required()
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(Invoice::MOST_QUANTITY)
                                    ->default(1)
                                    ->live(onBlur: true),
                                TextInput::make('unit_price')->label(__('Price each'))
                                    ->required()
                                    ->prefix('ETB')
                                    ->placeholder('300')
                                    ->rules([new ValidMoneyAmount])
                                    ->live(onBlur: true),
                            ]),
                    ]),
                Section::make(__('Invoice'))
                    ->description(__('Where it is raised and when it is due.'))
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 2])->schema([
                            Select::make('branch_id')->label(__('Branch'))
                                ->required()
                                ->native(false)
                                ->options(fn (): array => self::staff()->branchesWorkedAt()->pluck('name', 'id')->all())
                                ->default(fn (): ?int => $record->homeBranch !== null && self::staff()->worksAt($record->homeBranch) ? $record->home_branch_id : MemberResource::onlyBranchWorkedAt()),
                            DatePicker::make('due_on')->hint(Dates::otherCalendarHint())
                                ->label(__('Due by'))
                                ->native(false)
                                ->displayFormat('j M Y')
                                ->minDate(self::today()->toDateString())
                                ->helperText(__('Leave it empty for no due date.')),
                        ]),
                        Textarea::make('note')->label(__('Note'))
                            ->maxLength(500)
                            ->rows(2)
                            ->placeholder(__('Shown to the member with the invoice')),
                        TextEntry::make('total')
                            ->hiddenLabel()
                            ->icon(Heroicon::OutlinedInformationCircle)
                            ->color('gray')
                            ->state(fn (Get $get): string => self::summaryOf($get('lines'))),
                    ]),
            ])
            ->action(function (array $data, Member $record, Action $action): void {
                try {
                    $invoice = Invoice::raise(
                        self::staff(),
                        $record,
                        Branch::query()->findOrFail((int) $data['branch_id']),
                        self::linesFrom($data['lines'] ?? []),
                        filled($data['due_on'] ?? null) ? CarbonImmutable::parse((string) $data['due_on']) : null,
                        $data['note'] ?? null,
                    );
                } catch (InvoiceRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()
                    ->title(__('Invoice :invoice raised for :total.', ['invoice' => $invoice->label(), 'total' => $invoice->total->format()]))
                    ->body(__(':name is told. Take the payment from its page.', ['name' => $record->full_name]))
                    ->send();

                $action->redirect(InvoiceResource::getUrl('view', ['record' => $invoice]));
            });
    }

    /**
     * The form's lines as Invoice::raise() takes them.
     *
     * @param  array<array-key, mixed>  $lines
     * @return list<array{description: string, quantity: int, unit_price: Money, charge_id: int|null}>
     */
    private static function linesFrom(array $lines): array
    {
        return array_values(array_map(fn (array $line): array => [
            'description' => (string) ($line['description'] ?? ''),
            'quantity' => (int) ($line['quantity'] ?? 0),
            'unit_price' => Money::of((string) ($line['unit_price'] ?? '0')),
            'charge_id' => is_numeric($line['charge_id'] ?? null) ? (int) $line['charge_id'] : null,
        ], array_filter($lines, 'is_array')));
    }

    /**
     * "Total 650.00 ETB, 2 lines", as the lines are filled in.
     */
    private static function summaryOf(mixed $lines): string
    {
        $total = Money::zero();
        $count = 0;

        foreach (is_array($lines) ? $lines : [] as $line) {
            try {
                $price = Money::of((string) ($line['unit_price'] ?? ''));
            } catch (Throwable) {
                continue;
            }

            $quantity = (int) ($line['quantity'] ?? 0);

            if ($quantity > 0 && $price->isPositive()) {
                $total = $total->add($price->multiply($quantity));
                $count++;
            }
        }

        return $count === 0
            ? __('Add a line to see the total.')
            : trans_choice('{1} Total :total, 1 line|[2,*] Total :total, :count lines', $count, ['total' => $total->format()]);
    }

    private static function staff(): Staff
    {
        return app(CurrentStaff::class)->get();
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
