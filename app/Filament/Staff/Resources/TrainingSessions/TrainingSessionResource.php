<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\TrainingSessions;

use App\Domains\Billing\Fees\MissedFees;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Actions\LateFeeField;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\TrainingPacks\TrainingPackResource;
use App\Filament\Staff\Resources\TrainingSessions\Pages\ListTrainingSessions;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Training sessions (ADR 0052): today's and the week's at the desk, each
 * trainer's own, and those still to mark done or no-show. Times are the
 * gym's. Staff limited to some branches see the sessions of training sold at
 * theirs; a trainer sees only their own.
 */
class TrainingSessionResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = TrainingSession::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Training;

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return __('session');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Sessions');
    }

    public static function getNavigationLabel(): string
    {
        return self::isTrainer() ? __('My sessions') : __('Sessions');
    }

    /**
     * How many sessions members asked for are waiting for an answer.
     */
    public static function getNavigationBadge(): ?string
    {
        $waiting = self::getEloquentQuery()->where('status', TrainingSessionStatus::Requested)->where('starts_at', '>', CarbonImmutable::now())->count();

        return $waiting === 0 ? null : (string) $waiting;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedCalendarDays, __('No sessions here'), __('Book one from a member\'s training, or change the filters.'))
            ->defaultSort('starts_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['member', 'trainer.user', 'pack.package', 'pack.branch']))
            ->searchPlaceholder(__('Member name'))
            ->columns([
                TextColumn::make('starts_at')->label(__('When'))
                    ->weight(FontWeight::SemiBold)
                    ->formatStateUsing(fn (TrainingSession $record): string => self::whenOf($record))
                    ->description(fn (TrainingSession $record): string => __(':count minutes', ['count' => $record->minutes]))
                    ->sortable(),
                TextColumn::make('member.full_name')
                    ->label(__('Member'))
                    ->description(fn (TrainingSession $record): string => (string) $record->member?->phone)
                    ->searchable(),
                TextColumn::make('trainer.user.name')->label(__('Trainer'))->icon(Heroicon::OutlinedUser),
                Tables::badge('status'),
                TextColumn::make('pack.package.name')->label(__('Training'))
                    ->badge()
                    ->color('primary')
                    ->url(fn (TrainingSession $record): string => TrainingPackResource::getUrl('view', ['record' => $record->training_pack_id])),
                TextColumn::make('note')->label(__('Note'))->limit(40)->placeholder(__('None'))->toggleable(),
                TextColumn::make('pack.branch.name')->label(__('Branch'))->badge()->color('gray')->toggleable(),
                TextColumn::make('requested_by_member')->label(__('Booked'))
                    ->state(fn (TrainingSession $record): string => $record->requested_by_member ? __('In the app') : (string) $record->bookedBy?->user?->name)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('when')->label(__('When'))
                    ->native(false)
                    ->options([
                        'today' => __('Today'),
                        'tomorrow' => __('Tomorrow'),
                        'next_7_days' => __('The next 7 days'),
                        'to_mark' => __('To mark done or no-show'),
                        'asked' => __('Asked for in the app, to answer'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::when($query, $data['value'] ?? null)),
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options(Badges::options(TrainingSessionStatus::class)),
                SelectFilter::make('trainer')->label(__('Trainer'))
                    ->native(false)
                    ->visible(fn (): bool => ! self::isTrainer())
                    ->options(fn (): array => Staff::query()->withTrashed()->where('role', StaffRole::Trainer)->with('user')->get()
                        ->mapWithKeys(fn (Staff $staff): array => [$staff->id => (string) $staff->user?->name])
                        ->sort()
                        ->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('trainer_staff_id', (int) $data['value'])
                        : $query),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->options(fn (): array => self::theirBranches()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereRelation('pack', 'branch_id', (int) $data['value'])
                        : $query),
                SelectFilter::make('member')->label(__('Member'))
                    ->native(false)
                    ->relationship('member', 'full_name')
                    ->searchable(),
                Tables::dateRange('day', 'starts_at', __('Day'), isMoment: true),
            ])
            ->recordActions([
                ActionGroup::make([
                    self::confirmAction(),
                    self::declineAction(),
                    self::markAction('markDone', __('Mark done'), Heroicon::OutlinedCheckCircle, 'success', TrainingSessionStatus::Done),
                    self::markAction('markNoShow', __('Mark no-show'), Heroicon::OutlinedNoSymbol, 'warning', TrainingSessionStatus::NoShow),
                    self::cancelAction(),
                ]),
            ]);
    }

    /**
     * The sessions the staff member may see: of training at their branches,
     * and only their own for a trainer.
     *
     * @return Builder<TrainingSession>
     */
    public static function getEloquentQuery(): Builder
    {
        return TrainingSession::query()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTrainingSessions::route('/'),
        ];
    }

    /**
     * Mark a booked session done or no-show, once it has started; both use
     * up one of the training's sessions.
     */
    public static function markAction(string $name, string $label, Heroicon $icon, string $color, TrainingSessionStatus $status): Action
    {
        return Action::make($name)->label($label)
            ->icon($icon)
            ->color($color)
            ->visible(fn (TrainingSession $record): bool => $record->refusalToMark(CarbonImmutable::now()) === null && Gate::allows('update', $record))
            ->action(function (TrainingSession $record, Action $action) use ($status): void {
                $staff = app(CurrentStaff::class)->get();

                try {
                    $status === TrainingSessionStatus::Done
                        ? $record->markDone($staff, CarbonImmutable::now())
                        : $record->markNoShow($staff, CarbonImmutable::now());
                } catch (TrainingRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()
                    ->title($status === TrainingSessionStatus::Done ? __('Marked done.') : __('Marked no-show.'))
                    ->body($status === TrainingSessionStatus::NoShow ? LateFeeField::noteOnNoShow($record) : null)
                    ->send();
            });
    }

    /**
     * Confirm a session the member asked for in the app: it is booked, and
     * the member is told.
     */
    public static function confirmAction(): Action
    {
        return Action::make('confirmSession')->label(__('Confirm'))
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->visible(fn (TrainingSession $record): bool => $record->refusalToAnswer(CarbonImmutable::now()) === null && Gate::allows('update', $record))
            ->action(function (TrainingSession $record, Action $action): void {
                try {
                    $record->confirm(app(CurrentStaff::class)->get(), CarbonImmutable::now());
                } catch (TrainingRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Session confirmed. The member is told.'))->send();
            });
    }

    /**
     * Decline a session the member asked for: it goes back to their
     * training, and they are told to ask for another time.
     */
    public static function declineAction(): Action
    {
        return Action::make('declineSession')->label(__('Decline'))
            ->icon(Heroicon::OutlinedXMark)
            ->color('danger')
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedXMark)
            ->modalDescription(fn (TrainingSession $record): string => __('The member is told the trainer can\'t take the session on :when, and asks for another time.', ['when' => self::whenOf($record)]))
            ->visible(fn (TrainingSession $record): bool => $record->status === TrainingSessionStatus::Requested && Gate::allows('update', $record))
            ->action(function (TrainingSession $record, Action $action): void {
                try {
                    $record->decline(app(CurrentStaff::class)->get(), CarbonImmutable::now());
                } catch (TrainingRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Session declined. The member is told.'))->send();
            });
    }

    public static function cancelAction(): Action
    {
        return Action::make('cancelSession')->label(__('Cancel session'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->modalDescription(fn (TrainingSession $record): string => __('The session on :when is cancelled and given back to the training.', ['when' => self::whenOf($record)]))
            ->visible(fn (TrainingSession $record): bool => $record->status->holdsASession() && Gate::allows('update', $record))
            ->schema(fn (TrainingSession $record): array => [LateFeeField::for($record)])
            ->action(function (TrainingSession $record, array $data, Action $action): void {
                try {
                    MissedFees::cancelAsStaff($record, app(CurrentStaff::class)->get(), LateFeeField::charged($data), CarbonImmutable::now());
                } catch (TrainingRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Session cancelled.'))->send();
            });
    }

    /**
     * "ዓርብ፣ ኅዳር 18 (27/11) 07:00", or "Fri 27 Nov 07:00", in the gym's time.
     */
    public static function whenOf(TrainingSession $session): string
    {
        $local = $session->starts_at->setTimezone(self::gymTimezone());

        return Dates::dayOfWeek($local).' '.$local->format('H:i');
    }

    /**
     * @param  Builder<TrainingSession>  $query
     * @return Builder<TrainingSession>
     */
    private static function when(Builder $query, mixed $value): Builder
    {
        $timezone = self::gymTimezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();

        return match ($value) {
            'today' => $query->startingBetween($today->utc(), $today->addDay()->utc()),
            'tomorrow' => $query->startingBetween($today->addDay()->utc(), $today->addDays(2)->utc()),
            'next_7_days' => $query->startingBetween($today->utc(), $today->addDays(7)->utc()),
            'to_mark' => $query->where('status', TrainingSessionStatus::Booked)->where('starts_at', '<=', CarbonImmutable::now()),
            'asked' => $query->where('status', TrainingSessionStatus::Requested)->where('starts_at', '>', CarbonImmutable::now()),
            default => $query,
        };
    }

    /**
     * @return Builder<Branch>
     */
    private static function theirBranches(): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return $branchIds === null ? Branch::query() : Branch::query()->whereKey($branchIds);
    }

    private static function isTrainer(): bool
    {
        $currentStaff = app(CurrentStaff::class);

        return $currentStaff->has() && $currentStaff->get()->role === StaffRole::Trainer;
    }

    private static function gymTimezone(): string
    {
        return app(CurrentOrganization::class)->get()->timezone;
    }
}
