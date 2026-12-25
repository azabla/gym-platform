<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Payroll\Sheets\SalariesElsewhere;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\PayWarnings;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

/**
 * Approve what one person's month comes to (ADR 0080), after showing the
 * owner the amount and what to look at. Its page says whose it shows for.
 */
class ApprovePayAction extends Action
{
    private ?Closure $month = null;

    public static function getDefaultName(): ?string
    {
        return 'approvePay';
    }

    /**
     * @param  Closure(): CarbonImmutable  $month  the month the page shows
     */
    public function inMonth(Closure $month): static
    {
        $this->month = $month;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Approve'))
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->modalIcon(Heroicon::OutlinedCheckBadge)
            ->modalWidth(Width::Large)
            ->modalHeading(fn (Staff $record): string => __('Approve the pay of :name for :month', ['name' => (string) $record->user?->name, 'month' => Dates::month($this->monthShown())]))
            ->modalDescription(fn (): string => self::whatApprovingDoes($this->monthShown()))
            ->modalSubmitActionLabel(__('Approve'))
            ->fillForm(fn (Staff $record): array => ['seen_minor' => $this->sheetOf($record)?->net()->minor])
            ->schema(fn (Staff $record): array => $this->fields($record))
            ->action(function (array $data, Staff $record, Action $action): void {
                try {
                    $pay = MonthPay::approve(
                        $record,
                        $this->monthShown(),
                        Money::ofMinor((int) ($data['seen_minor'] ?? 0)),
                        (bool) ($data['agreed_in_writing'] ?? false),
                        app(CurrentStaff::class)->get(),
                    );
                } catch (PayRefused $refusal) {
                    if ($refusal->field !== 'net') {
                        Refusals::halt($action, $refusal);
                    }

                    // What they saw no longer holds, so they open it again to see what does.
                    Notification::make()->danger()->title($refusal->getMessage())->send();
                    $action->cancel();

                    return;
                }

                Notification::make()->success()->title(__('Approved: :net for :name.', ['net' => $pay->sheet()->net()->format(), 'name' => (string) $record->user?->name]))->send();
            });
    }

    /**
     * What approving does, and what happens to a month that isn't over yet.
     */
    public static function whatApprovingDoes(CarbonImmutable $month): string
    {
        $isOver = app(CurrentOrganization::class)->get()->today()->greaterThan($month->endOfMonth());

        return $isOver
            ? __('This fixes the amounts, and they can be paid. What changes in the month afterwards is suggested in the next one.')
            : __('This month isn\'t over. Approving fixes the amounts now; what still changes is suggested in the next month.');
    }

    /**
     * @return list<Component>
     */
    private function fields(Staff $person): array
    {
        $sheet = $this->sheetOf($person);

        if ($sheet === null) {
            return [];
        }

        $warnings = PayWarnings::inFull($sheet, SalariesElsewhere::naming(new Collection([$person]), $sheet->month)[$person->id] ?? null);

        return [
            Hidden::make('seen_minor'),
            Grid::make(3)->schema([
                TextEntry::make('earned')->label(__('Earned'))->state($sheet->earned()->format()),
                TextEntry::make('taken_off')->label(__('Deductions'))->state($sheet->takenOff()->format()),
                TextEntry::make('net')->label(__('To pay'))->state($sheet->net()->format())->weight(FontWeight::Bold),
            ]),
            ...array_map(fn (string $warning): Callout => Callout::make($warning)->warning(), $warnings),
            Checkbox::make('agreed_in_writing')
                ->label(__('They agreed to it in writing'))
                ->visible($sheet->takesOffMoreThanAThird())
                ->accepted($sheet->takesOffMoreThanAThird()),
        ];
    }

    private function monthShown(): CarbonImmutable
    {
        return $this->month === null ? app(CurrentOrganization::class)->get()->today()->startOfMonth() : ($this->month)();
    }

    private function sheetOf(Staff $person): ?PaySheet
    {
        return app(PaySheets::class)->for($person, $this->monthShown(), CarbonImmutable::now());
    }
}
