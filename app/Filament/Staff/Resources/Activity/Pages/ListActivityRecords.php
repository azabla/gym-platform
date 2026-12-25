<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Activity\Pages;

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Resources\Activity\ActivityRecordResource;
use App\Reports\Csv;
use App\Reports\MoneyLogReport;
use App\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListActivityRecords extends ListRecords
{
    protected static string $resource = ActivityRecordResource::class;

    /**
     * Download what the list shows, with its filters, as a CSV file (ADR
     * 0069). With no days chosen, the last 30 days.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadMoneyLog')
                ->label(__('Download CSV'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->visible(fn (): bool => Gate::allows('export', ActivityRecord::class))
                ->action(fn (): StreamedResponse => Csv::download($this->reportOfTheFilters())),
        ];
    }

    private function reportOfTheFilters(): MoneyLogReport
    {
        $filters = $this->tableFilters ?? [];
        $gym = app(CurrentOrganization::class)->get();
        $today = $gym->today();
        $from = $filters['occurred_at']['from'] ?? null;
        $to = $filters['occurred_at']['to'] ?? null;
        $branch = $filters['branch']['value'] ?? null;
        $staff = $filters['staff']['value'] ?? null;
        $flagged = $filters['flagged']['value'] ?? null;

        return new MoneyLogReport(
            new ReportPeriod(
                $gym,
                filled($from) ? CarbonImmutable::parse((string) $from) : $today->subDays(29),
                filled($to) ? CarbonImmutable::parse((string) $to) : $today,
                filled($branch) ? [(int) $branch] : app(CurrentStaff::class)->get()->limitedToBranchIds(),
            ),
            app(CurrentStaff::class)->get(),
            filled($staff) ? (int) $staff : null,
            array_values(array_filter(array_map(fn (mixed $action): ?ActivityAction => ActivityAction::tryFrom((string) $action), (array) ($filters['action']['values'] ?? [])))),
            $flagged === null || $flagged === '' ? null : (bool) $flagged,
        );
    }
}
