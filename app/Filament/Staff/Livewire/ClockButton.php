<?php

declare(strict_types=1);

namespace App\Filament\Staff\Livewire;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Exceptions\ClockInRefused;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\ShiftTexts;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Clock in or out from any page of the panel (ADR 0079), with the code the
 * screen at the branch shows. It shows once a screen is set up at one of the
 * staff member's branches.
 */
class ClockButton extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    public function render(): View
    {
        $open = Gate::allows('viewOwn', Shift::class) ? ClockIn::openOf(self::staff()) : null;

        return view('staff-panel.clock-button', [
            'isIn' => $open !== null,
            'canClockIn' => $open === null && Gate::allows('viewOwn', Shift::class) && self::branchesWithAScreen() !== [],
        ]);
    }

    public function clockInAction(): Action
    {
        return Action::make('clockIn')->label(__('Clock in'))
            ->icon(Heroicon::OutlinedArrowRightEndOnRectangle)
            ->color('gray')
            ->size('sm')
            ->authorize(fn (): bool => Gate::allows('viewOwn', Shift::class))
            ->modalIcon(Heroicon::OutlinedClock)
            ->modalWidth(Width::Medium)
            ->modalDescription(fn (): string => self::aboutTheirShift())
            ->modalSubmitActionLabel(__('Clock in'))
            ->fillForm(fn (): array => ['branch_id' => self::branchForNow()])
            ->schema([
                Select::make('branch_id')->label(__('Branch'))
                    ->native(false)
                    ->required()
                    ->options(fn (): array => self::branchesWithAScreen()),
                self::codeField(),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    $clockIn = ClockIn::in(self::staff(), Branch::query()->findOrFail((int) $data['branch_id']), (string) $data['code'], CarbonImmutable::now());
                } catch (ClockInRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Clocked in at :time.', ['time' => self::timeOf($clockIn->clocked_in_at)]))->send();
            });
    }

    public function clockOutAction(): Action
    {
        return Action::make('clockOut')->label(fn (): string => __('Clock out (in since :time)', ['time' => self::timeOf(ClockIn::openOf(self::staff())?->clocked_in_at)]))
            ->icon(Heroicon::OutlinedArrowLeftStartOnRectangle)
            ->color('success')
            ->size('sm')
            ->authorize(fn (): bool => Gate::allows('viewOwn', Shift::class))
            ->modalIcon(Heroicon::OutlinedClock)
            ->modalWidth(Width::Medium)
            ->modalHeading(__('Clock out'))
            ->modalDescription(fn (): string => __('Type the code the screen at :branch shows.', ['branch' => (string) ClockIn::openOf(self::staff())?->branch?->name]))
            ->modalSubmitActionLabel(__('Clock out'))
            ->schema([self::codeField()])
            ->action(function (array $data, Action $action): void {
                try {
                    $clockIn = ClockIn::out(self::staff(), (string) $data['code'], CarbonImmutable::now());
                } catch (ClockInRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Clocked out at :time, after :duration.', [
                    'time' => self::timeOf($clockIn->clocked_out_at),
                    'duration' => ShiftTexts::duration($clockIn->minutes()),
                ]))->send();
            });
    }

    private static function codeField(): TextInput
    {
        return TextInput::make('code')->label(__('Code'))
            ->required()
            ->autofocus()
            ->autocomplete(false)
            ->inputMode('numeric')
            ->mask(str_repeat('9', ClockInScreen::DIGITS))
            ->length(ClockInScreen::DIGITS)
            ->placeholder('4821')
            ->helperText(__('The 4 digits on the screen at the branch. They change every minute.'));
    }

    /**
     * Their shift now or next today, and whether their last time was closed
     * for them.
     */
    private static function aboutTheirShift(): string
    {
        $shift = self::shiftForNow();
        $last = ClockIn::query()->where('staff_id', self::staff()->id)->counted()->orderByDesc('clocked_in_at')->first();
        $lines = [$shift === null
            ? __('You have no shift now. Your time still counts, as extra.')
            : __('Your shift: :hours at :branch.', ['hours' => ShiftTexts::hours($shift, self::timezone()), 'branch' => (string) $shift->branch?->name])];

        if ($last?->isToCheck() === true) {
            $lines[] = __('You didn\'t clock out on :day. Tell a manager when you left.', ['day' => Dates::dayOfWeek($last->clocked_in_at->setTimezone(self::timezone()))]);
        }

        return implode(' ', $lines);
    }

    /**
     * The shift going on, or starting within two hours.
     */
    private static function shiftForNow(): ?Shift
    {
        $now = CarbonImmutable::now();

        return Shift::query()->with('branch')
            ->where('staff_id', self::staff()->id)
            ->onTheRota()
            ->where('ends_at', '>', $now->utc())
            ->where('starts_at', '<=', $now->addHours(ClockIn::HOURS_BEFORE_A_SHIFT)->utc())
            ->orderBy('starts_at')
            ->first();
    }

    /**
     * The branch of the shift, or the only one there is.
     */
    private static function branchForNow(): ?int
    {
        $branches = self::branchesWithAScreen();
        $branchId = self::shiftForNow()?->branch_id;

        return match (true) {
            $branchId !== null && isset($branches[$branchId]) => $branchId,
            count($branches) === 1 => array_key_first($branches),
            default => null,
        };
    }

    /**
     * The staff member's branches where a screen shows the code, by id.
     *
     * @return array<int, string>
     */
    private static function branchesWithAScreen(): array
    {
        $branchIds = ClockInScreen::query()->working()->distinct()->pluck('branch_id')->map(fn (mixed $id): int => (int) $id)->all();

        if ($branchIds === []) {
            return [];
        }

        return self::staff()->branchesWorkedAt()->whereIn('id', $branchIds)->mapWithKeys(fn (Branch $branch): array => [(int) $branch->id => (string) $branch->name])->all();
    }

    private static function timeOf(?CarbonImmutable $moment): string
    {
        return $moment === null ? '' : $moment->setTimezone(self::timezone())->format('H:i');
    }

    private static function timezone(): string
    {
        return app(CurrentOrganization::class)->get()->timezone;
    }

    private static function staff(): Staff
    {
        return app(CurrentStaff::class)->get();
    }
}
