<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Book a session of a member's training with its trainer (ADR 0052): on the
 * training's page, or from the sessions list choosing the training. The day
 * and time are the gym's; the session is stored in UTC.
 */
class BookSessionAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'bookSession';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Book session'))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->modalIcon(Heroicon::OutlinedCalendarDays)
            ->modalWidth(Width::Large)
            ->modalDescription(fn (?TrainingPack $record): string => $record === null
                ? __('Choose the member\'s training, then the day and time.')
                : self::packSummary($record))
            ->visible(fn (?TrainingPack $record): bool => $record === null
                ? Gate::allows('create', TrainingSession::class)
                : Gate::allows('book', $record) && $record->sessionsLeftToBook() > 0 && $record->statusOn(self::today())->canBook())
            ->schema(fn (?TrainingPack $record): array => [
                Select::make('training_pack_id')
                    ->label(__('Training'))
                    ->required()
                    ->native(false)
                    ->searchable()
                    ->visible($record === null)
                    ->options(fn (): array => self::packsToBook())
                    ->live(),
                Grid::make(3)->schema([
                    DatePicker::make('day')->hint(Dates::otherCalendarHint())->live()
                        ->label(__('Day'))
                        ->required()
                        ->native(false)
                        ->displayFormat('j M Y')
                        ->default(self::today()->toDateString()),
                    Select::make('time')
                        ->label(__('Time'))
                        ->required()
                        ->native(false)
                        ->options(fn (Get $get): array => self::freeTimesFor($record, $get('training_pack_id'), $get('day'), $get('minutes')))
                        ->placeholder(__('A free time'))
                        ->helperText(__('The trainer\'s free times that day.')),
                    Select::make('minutes')
                        ->label(__('Length'))
                        ->required()
                        ->native(false)
                        ->live()
                        ->default(60)
                        ->options(collect(TrainingSession::LENGTHS)->mapWithKeys(fn (int $minutes): array => [$minutes => __(':count minutes', ['count' => $minutes])])->all()),
                ]),
                Textarea::make('note')
                    ->label(__('Note'))
                    ->placeholder(__('Legs and core'))
                    ->helperText(__('For the trainer, such as what to work on.'))
                    ->maxLength(500)
                    ->rows(2),
                TextEntry::make('pack_summary')
                    ->hiddenLabel()
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->color('gray')
                    ->visible($record === null)
                    ->state(fn (Get $get): ?string => is_numeric($get('training_pack_id'))
                        ? self::packSummary(TrainingPack::query()->findOrFail((int) $get('training_pack_id')))
                        : null),
            ])
            ->action(function (array $data, ?TrainingPack $record, Action $action): void {
                $pack = $record ?? TrainingPack::query()->findOrFail((int) $data['training_pack_id']);

                if (Gate::denies('book', $pack)) {
                    $action->halt();
                }

                $gym = app(CurrentOrganization::class)->get();
                $startsAt = CarbonImmutable::parse(((string) $data['day']).' '.substr((string) $data['time'], 0, 5), $gym->timezone);

                try {
                    $session = $pack->book($startsAt, (int) $data['minutes'], app(CurrentStaff::class)->get(), CarbonImmutable::now(), filled($data['note'] ?? null) ? (string) $data['note'] : null);
                } catch (TrainingRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()
                    ->title(__('Session booked for :when.', ['when' => Dates::dayOfWeek($startsAt).' '.$session->starts_at->setTimezone($gym->timezone)->format('H:i')]))
                    ->send();
            });
    }

    /**
     * The trainer's free start times on the day, "07:00" => "07:00", in the
     * gym's time (ADR 0054).
     *
     * @return array<string, string>
     */
    private static function freeTimesFor(?TrainingPack $record, mixed $packId, mixed $day, mixed $minutes): array
    {
        $pack = $record ?? (is_numeric($packId) ? TrainingPack::query()->find((int) $packId) : null);

        if ($pack === null || ! is_string($day) || $day === '' || ! is_numeric($minutes)) {
            return [];
        }

        $timezone = app(CurrentOrganization::class)->get()->timezone;

        return collect($pack->freeTimes(CarbonImmutable::parse($day), (int) $minutes, CarbonImmutable::now()))
            ->mapWithKeys(fn (CarbonImmutable $startsAt): array => [$startsAt->setTimezone($timezone)->format('H:i') => $startsAt->setTimezone($timezone)->format('H:i')])
            ->all();
    }

    /**
     * "Hana Girma with Abebe: 6 of 10 sessions left to book, until 28 Jan 2027."
     */
    public static function packSummary(TrainingPack $pack): string
    {
        return __(':member with :trainer: :left of :count sessions left to book, until :ends_on.', [
            'member' => (string) $pack->member?->full_name,
            'trainer' => (string) $pack->trainer?->user?->name,
            'left' => $pack->sessionsLeftToBook(),
            'count' => $pack->sessions_count,
            'ends_on' => Dates::short($pack->ends_on),
        ]);
    }

    /**
     * The training the staff member can book on, "Hana Girma · 10 sessions
     * with Abebe": still running with a session to book, at their branches,
     * and only their own for a trainer.
     *
     * @return array<int, string>
     */
    private static function packsToBook(): array
    {
        $staff = app(CurrentStaff::class)->get();
        $branchIds = $staff->limitedToBranchIds();
        $today = self::today();

        return TrainingPack::query()
            ->notCancelled()
            ->where('ends_on', '>=', $today->toDateString())
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->when($staff->role === StaffRole::Trainer, fn ($query) => $query->where('trainer_staff_id', $staff->id))
            ->withSessionCounts()
            ->with(['member', 'package', 'trainer.user'])
            ->get()
            ->filter(fn (TrainingPack $pack): bool => $pack->sessionsLeftToBook() > 0)
            ->mapWithKeys(fn (TrainingPack $pack): array => [$pack->id => __(':member · :package with :trainer', [
                'member' => (string) $pack->member?->full_name,
                'package' => (string) $pack->package?->name,
                'trainer' => (string) $pack->trainer?->user?->name,
            ])])
            ->sort()
            ->all();
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
