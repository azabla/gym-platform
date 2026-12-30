<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets;

use App\Dashboards\StaffDashboard;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Training\Models\TrainingPackage;
use App\Filament\Staff\Resources\CheckIns\CheckInResource;
use App\Filament\Staff\Resources\ClassPasses\ClassPassResource;
use App\Filament\Staff\Resources\Leads\LeadResource;
use App\Filament\Staff\Resources\TrainingPacks\TrainingPackResource;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Check-ins, members and memberships sold, which every staff member sees.
 */
class GymOverview extends StatsOverviewWidget
{
    use ReadsDashboardFilters;

    protected static ?int $sort = 2;

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $dashboard = app(StaffDashboard::class);
        $checkIns = $dashboard->checkIns($this->gym(), $this->from(), $this->to(), $this->branchIds());
        $members = $dashboard->members($this->gym(), $this->from(), $this->to(), $this->branchIds());
        $sold = $members['memberships_sold'];
        $toReview = CheckIn::query()->madeAtAnyOf($this->branchIds())->where('server_disagrees', true)->count();

        $inside = $dashboard->insideNow($this->branchIds());

        $stats = [
            Stat::make(__('Check-ins'), (string) $checkIns['allowed'])
                ->description(__(':count turned away', ['count' => $checkIns['denied']]))
                ->descriptionIcon(Heroicon::OutlinedArrowRightEndOnRectangle)
                ->color($checkIns['denied'] > 0 ? 'warning' : 'success')
                ->chart($this->checkInsOfTheLastWeek()),
            Stat::make(__('In now, about'), (string) $inside['total'])
                ->description($this->insideMeans())
                ->descriptionIcon(Heroicon::OutlinedUserGroup)
                ->color('info'),
            Stat::make(__('Members with a valid membership today'), (string) $members['active'])
                ->description(__('Active or frozen'))
                ->descriptionIcon(Heroicon::OutlinedUsers)
                ->color('primary'),
            Stat::make(__('New members'), (string) $members['new'])
                ->description(__('Registered in the period'))
                ->descriptionIcon(Heroicon::OutlinedUserPlus)
                ->color('info'),
            Stat::make(__('Memberships sold'), (string) ($sold['at_the_desk'] + $sold['in_the_app']))
                ->description(__(':desk at the desk, :app in the app', ['desk' => $sold['at_the_desk'], 'app' => $sold['in_the_app']]))
                ->descriptionIcon(Heroicon::OutlinedShoppingCart)
                ->color('success'),
        ];

        // Personal training, for gyms that sell it (ADR 0052).
        if (TrainingPackage::query()->withTrashed()->exists()) {
            $stats[] = Stat::make(__('Training sold'), (string) $members['training_sold'])
                ->description(trans_choice('{0} No sessions given|{1} 1 session given|[2,*] :count sessions given', $members['sessions_given']))
                ->descriptionIcon(Heroicon::OutlinedRectangleStack)
                ->color('success')
                ->url(TrainingPackResource::getUrl('index'));
        }

        // Class passes, for gyms that sell them (ADR 0057).
        if (ClassPassType::query()->withTrashed()->exists()) {
            $stats[] = Stat::make(__('Class passes sold'), (string) $members['class_passes_sold'])
                ->descriptionIcon(Heroicon::OutlinedTicket)
                ->color('success')
                ->url(ClassPassResource::getUrl('index'));
        }

        // Leads, for those who work with them once there are any (ADR 0075).
        if (Gate::allows('viewAny', Lead::class) && Lead::query()->exists()) {
            $leads = $dashboard->leads($this->gym(), $this->from(), $this->to(), $this->branchIds());
            $stats[] = Stat::make(__('New leads'), (string) $leads['new'])
                ->description($leads['share_joined'] === null
                    ? __(':trials trials, :joined joined', ['trials' => $leads['trials'], 'joined' => $leads['joined']])
                    : __(':trials trials, :joined joined; :share% of the new ones joined', ['trials' => $leads['trials'], 'joined' => $leads['joined'], 'share' => $leads['share_joined']]))
                ->descriptionIcon(Heroicon::OutlinedMegaphone)
                ->color('info')
                ->url(LeadResource::getUrl('index'));
        }

        // Offline scans the server would have decided otherwise (ADR 0038).
        if ($toReview > 0) {
            $stats[] = Stat::make(__('Check-ins to review'), (string) $toReview)
                ->description(__('Made offline; the server disagrees'))
                ->descriptionIcon(Heroicon::OutlinedExclamationTriangle)
                ->color('warning')
                ->url(CheckInResource::getUrl('index', ['filters' => ['needs_review' => ['isActive' => true]]]));
        }

        return $stats;
    }

    /**
     * Visits let in on each of the seven days up to the period's end, for
     * the check-ins stat's sparkline.
     *
     * @return list<float>
     */
    private function checkInsOfTheLastWeek(): array
    {
        $trends = app(StaffDashboard::class)->trends($this->gym(), $this->to()->subDays(6), $this->to(), $this->branchIds(), seesMoney: false);

        return array_map(fn (array $day): float => (float) $day['allowed'], $trends['check_ins_by_day']);
    }

    /**
     * How long ago members in now were let in, which branches may set
     * differently (ADR 0087).
     */
    private function insideMeans(): string
    {
        $minutes = Branch::query()->when($this->branchIds() !== null, fn (Builder $query) => $query->whereKey($this->branchIds()))->pluck('id')
            ->map(fn (mixed $id): int => GymRules::at((int) $id, $this->gym())->inside_minutes);
        [$least, $most] = [(int) $minutes->min(), (int) $minutes->max()];

        return $least === $most
            ? __('Let in during the last :minutes minutes', ['minutes' => $most])
            : __('Let in during the last :least to :most minutes, by branch', ['least' => $least, 'most' => $most]);
    }
}
