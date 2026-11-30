<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Attendance\Enums\CheckInResult;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Organizations\Models\AnnouncedHoliday;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\EthiopianCalendar\Holiday;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Photos;
use App\Filament\Staff\Support\TranslatesItsTitle;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * A screen for a tablet at the door (ADR 0050): the latest check-ins at a
 * branch with photo, name and let in or turned away, today's count and
 * about how many are in now, refreshing by itself every 5 seconds. Any
 * staff member at the branch opens it; it only shows.
 */
class DoorScreen extends Page
{
    use TranslatesItsTitle;

    /** How many check-ins show. */
    public const LATEST = 12;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTv;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::FrontDesk;

    protected static ?int $navigationSort = 9;

    protected static string $routePath = 'door';

    protected static ?string $title = 'Door screen';

    protected string $view = 'staff-panel.door-screen';

    protected Width|string|null $maxContentWidth = Width::Full;

    #[Url]
    public ?int $branch = null;

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', CheckIn::class);
    }

    public function mount(): void
    {
        $this->branch ??= $this->branches()->count() === 1 ? (int) $this->branches()->first()?->getKey() : null;
    }

    /**
     * @return Collection<int, Branch>
     */
    public function branches(): Collection
    {
        return app(CurrentStaff::class)->get()->branchesWorkedAt()->sortBy('name')->values();
    }

    /**
     * @return Collection<int, CheckIn>
     */
    public function latest(): Collection
    {
        return CheckIn::query()
            ->madeAtAnyOf($this->branchIds())
            ->with(['member' => fn ($query) => $query->withTrashed(), 'branch'])
            ->latest('checked_in_at')
            ->limit(self::LATEST)
            ->get();
    }

    /**
     * Today's count where the gym is: let in and turned away.
     *
     * @return array{allowed: int, denied: int}
     */
    public function today(): array
    {
        $gym = app(CurrentOrganization::class)->get();
        $startOfToday = CarbonImmutable::parse($gym->today()->toDateString(), $gym->timezone)->utc();
        $counts = CheckIn::query()
            ->madeAtAnyOf($this->branchIds())
            ->where('checked_in_at', '>=', $startOfToday)
            ->groupBy('result')
            ->selectRaw('result, COUNT(*) AS total')
            ->toBase()
            ->pluck('total', 'result');

        return [
            'allowed' => (int) ($counts[CheckInResult::Allowed->value] ?? 0),
            'denied' => (int) ($counts[CheckInResult::Denied->value] ?? 0),
        ];
    }

    /**
     * Tomorrow's public holiday, if any, so the door knows (ADR 0051).
     */
    public function tomorrowsHoliday(): ?string
    {
        $tomorrow = app(CurrentOrganization::class)->get()->today()->addDay();
        $holidays = AnnouncedHoliday::holidaysBetween($tomorrow, $tomorrow);

        return $holidays === [] ? null : implode(', ', array_map(fn (Holiday $holiday): string => __($holiday->holiday->label()), $holidays));
    }

    public function insideNow(): int
    {
        return array_sum(CheckIn::insideNow($this->branchIds()));
    }

    public function photoOf(CheckIn $checkIn): string
    {
        return Photos::urlFor($checkIn->member);
    }

    public function timeOf(CheckIn $checkIn): string
    {
        return $checkIn->checked_in_at->setTimezone(app(CurrentOrganization::class)->get()->timezone)->format('H:i');
    }

    /**
     * The branch chosen, if it is one of the staff member's, or all of theirs.
     *
     * @return list<int>
     */
    private function branchIds(): array
    {
        $theirs = array_map('intval', $this->branches()->modelKeys());

        return $this->branch !== null && in_array($this->branch, $theirs, true) ? [$this->branch] : $theirs;
    }
}
