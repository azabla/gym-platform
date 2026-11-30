<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\TranslatesItsTitle;
use App\Reports\Csv;
use App\Reports\DailyClosing;
use App\Reports\DailyClosingReport;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * One branch's day, for closing up (ADR 0050): money taken by method,
 * refunds, voids, expenses and cash counts, check-ins and sales, on one page
 * to print, or as a CSV file. For the roles that see the gym's money.
 */
class DailyClosingPage extends Page
{
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Reports;

    protected static ?int $navigationSort = 3;

    protected static string $routePath = 'daily-closing';

    protected static ?string $title = 'Daily closing';

    protected string $view = 'staff-panel.daily-closing';

    #[Url]
    public ?int $branch = null;

    #[Url]
    public ?string $date = null;

    public static function canAccess(): bool
    {
        return Gate::allows('export', Payment::class);
    }

    public function mount(): void
    {
        $this->branch ??= (int) $this->branches()->first()?->getKey();
        $this->date ??= app(CurrentOrganization::class)->get()->today()->toDateString();
    }

    /**
     * @return Collection<int, Branch>
     */
    public function branches(): Collection
    {
        return app(CurrentStaff::class)->get()->branchesWorkedAt()->sortBy('name')->values();
    }

    public function closing(): ?DailyClosing
    {
        $branch = $this->branches()->firstWhere('id', $this->branch);
        $day = $this->day();

        return $branch === null || $day === null ? null : new DailyClosing(app(CurrentOrganization::class)->get(), $branch, $day);
    }

    public function methodLabel(string $method): string
    {
        return __(PaymentMethod::from($method)->label());
    }

    public function dayLabel(): string
    {
        $day = $this->day();

        return $day === null ? '' : Dates::long($day);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')
                ->label(__('Print'))
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->alpineClickHandler('window.print()'),
            Action::make('downloadCsv')
                ->label(__('Download CSV'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->action(function (): ?StreamedResponse {
                    $closing = $this->closing();

                    return $closing === null ? null : Csv::download(new DailyClosingReport($closing));
                }),
        ];
    }

    private function day(): ?CarbonImmutable
    {
        if ($this->date === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->date) !== 1) {
            return null;
        }

        return CarbonImmutable::parse($this->date)->startOfDay();
    }
}
