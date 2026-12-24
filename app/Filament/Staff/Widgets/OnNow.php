<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets;

use App\Domains\Shifts\Enums\ShiftState;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Standings\ShiftStandings;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\ShiftTexts;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use Carbon\CarbonImmutable;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Who is clocked in now at the staff member's branches (ADR 0079), for
 * everyone; those who see the rota are also told who hasn't come yet. Only at
 * a gym that clocks in.
 */
class OnNow extends TableWidget
{
    use ReadsDashboardFilters;

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return (Gate::allows('viewOwn', Shift::class) || Gate::allows('viewAny', Shift::class))
            && (ClockInScreen::query()->working()->exists() || ClockIn::query()->counted()->whereNull('clocked_out_at')->exists());
    }

    public function table(Table $table): Table
    {
        $timezone = $this->gym()->timezone;

        return $table
            ->heading(__('Staff in now'))
            ->description(fn (): ?string => Gate::allows('viewAny', Shift::class) ? $this->notInYet() : null)
            ->query(fn (): Builder => ClockIn::query()
                ->counted()
                ->whereNull('clocked_out_at')
                ->when($this->branchIds() !== null, fn (Builder $query) => $query->whereIn('branch_id', $this->branchIds() ?? []))
                ->with(['staff.user', 'branch'])
                ->orderBy('clocked_in_at'))
            ->columns([
                TextColumn::make('staff.user.name')->label(__('Staff member')),
                TextColumn::make('role')->label(__('Role'))
                    ->state(fn (ClockIn $record): ?string => $record->staff === null ? null : Badges::label($record->staff->role))
                    ->badge()
                    ->color('gray'),
                TextColumn::make('branch.name')->label(__('Branch')),
                TextColumn::make('clocked_in_at')->label(__('In since'))
                    ->formatStateUsing(fn (ClockIn $record): string => $record->clocked_in_at->setTimezone($timezone)->format('H:i')),
            ])
            ->emptyStateIcon(Heroicon::OutlinedClock)
            ->emptyStateHeading(__('Nobody is clocked in'))
            ->paginated([5, 10, 25])
            ->defaultPaginationPageOption(5);
    }

    /**
     * "Not in yet: Hana Girma (06:00–14:00, Main)", or null when everyone came.
     */
    private function notInYet(): ?string
    {
        $now = CarbonImmutable::now();
        $goingOn = Shift::query()
            ->onTheRota()
            ->where('starts_at', '<=', $now->utc())
            ->where('ends_at', '>', $now->utc())
            ->when($this->branchIds() !== null, fn (Builder $query) => $query->whereIn('branch_id', $this->branchIds() ?? []))
            ->with(['staff.user', 'branch'])
            ->orderBy('starts_at')
            ->get();
        $standings = ShiftStandings::of($this->gym(), $goingOn->toBase(), $now);
        $late = $goingOn->filter(fn (Shift $shift): bool => $standings[$shift->id]->state === ShiftState::Late)
            ->map(fn (Shift $shift): string => "{$shift->staff?->user?->name} (".ShiftTexts::hours($shift, $this->gym()->timezone).", {$shift->branch?->name})");

        return $late->isEmpty() ? null : __('Not in yet: :people', ['people' => $late->implode(', ')]);
    }
}
