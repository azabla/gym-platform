<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\PlanRequests;

use App\Domains\Organizations\Models\Organization;
use App\Domains\PlatformBilling\Enums\PlanRequestOutcome;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\PlatformBilling\GymBills;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlanRequest;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Filament\Admin\Resources\Gyms\GymBilling;
use App\Filament\Admin\Resources\Gyms\GymResource;
use App\Filament\Admin\Resources\PlanRequests\Pages\ListPlanRequests;
use App\Filament\Admin\Support\ChecksTheKindOfAdmin;
use App\Filament\Staff\Support\Tables;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;

/**
 * Owners asking for another platform plan (ADR 0081), for platform admins:
 * accepting one opens the gym's plan and terms as Change plan does, and
 * declining one says why. The menu counts those waiting.
 */
class PlanRequestResource extends Resource
{
    use ChecksTheKindOfAdmin;

    protected static ?string $model = PlanRequest::class;

    protected static ?string $modelLabel = 'plan request';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHandRaised;

    protected static ?int $navigationSort = 3;

    /** @var array<string, string> */
    private const STATUSES = ['waiting' => 'Waiting', 'accepted' => 'Accepted', 'declined' => 'Declined', 'withdrawn' => 'Withdrawn'];

    /** @var array<string, string> */
    private const STATUS_COLORS = ['waiting' => 'warning', 'accepted' => 'success', 'declined' => 'danger', 'withdrawn' => 'gray'];

    /**
     * @return Builder<PlanRequest>
     */
    public static function getEloquentQuery(): Builder
    {
        return PlanRequest::query()->acrossOrganizations()->with(['organization', 'plan', 'askedBy.user', 'answeredBy']);
    }

    public static function getNavigationBadge(): ?string
    {
        $waiting = PlanRequest::query()->acrossOrganizations()->waiting()->count();

        return $waiting === 0 ? null : (string) $waiting;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedHandRaised, 'No requests', 'When an owner asks for another plan, it shows here.')
            ->defaultSort('created_at', 'desc')
            ->searchPlaceholder('Gym')
            ->columns([
                TextColumn::make('organization.name')
                    ->label('Gym')
                    ->weight(FontWeight::SemiBold)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn('organization_id', Organization::query()->whereRaw('name ILIKE ?', ['%'.$search.'%'])->select('id')))
                    ->description(fn (PlanRequest $record): string => 'Asked '.$record->created_at->setTimezone('Africa/Addis_Ababa')->format('j M Y'))
                    ->url(fn (PlanRequest $record): string => GymResource::getUrl('view', ['record' => $record->organization_id])),
                TextColumn::make('plan.name')
                    ->label('Asks for')
                    ->description(fn (PlanRequest $record, HasTable $livewire): string => (self::planNamesOf($livewire)[(int) $record->organization_id] ?? 'Not billed').' now'),
                TextColumn::make('note')
                    ->placeholder('—')
                    ->wrap()
                    ->lineClamp(3)
                    ->extraAttributes(['style' => 'min-width: 13rem'])
                    ->tooltip(fn (PlanRequest $record): ?string => $record->note),
                TextColumn::make('askedBy.user.name')
                    ->label('Asked by')
                    ->description(fn (PlanRequest $record): ?string => $record->askedBy->user->phone),
                TextColumn::make('created_at')->label('Asked on')->dateTime('j M Y, H:i', 'Africa/Addis_Ababa')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')
                    ->state(fn (PlanRequest $record): string => $record->outcome->value ?? 'waiting')
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state])
                    ->badge()
                    ->color(fn (string $state): string => self::STATUS_COLORS[$state])
                    ->description(fn (PlanRequest $record): ?string => $record->decline_reason),
                TextColumn::make('answered_at')->label('Answered on')->dateTime('j M Y, H:i', 'Africa/Addis_Ababa')->placeholder('—')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('answeredBy.name')->label('Answered by')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->native(false)
                    ->options(self::STATUSES)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'waiting' => $query->whereNull('answered_at'),
                        default => $query->where('outcome', PlanRequestOutcome::from((string) $data['value'])),
                    }),
                SelectFilter::make('gym')
                    ->native(false)
                    ->searchable()
                    ->options(fn (): array => Organization::query()->orderBy('name')->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('organization_id', (int) $data['value']) : $query),
                SelectFilter::make('plan')
                    ->label('Asks for')
                    ->native(false)
                    ->options(fn (): array => PlatformPlan::query()->orderBy('monthly_price_minor')->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('platform_plan_id', (int) $data['value']) : $query),
                Tables::dateRange('asked', 'created_at', 'Asked on'),
            ])
            ->recordActions([
                self::acceptAction(),
                self::declineAction(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPlanRequests::route('/'),
        ];
    }

    private static function acceptAction(): Action
    {
        return Action::make('accept')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (PlanRequest $record): bool => $record->isWaiting() && ! $record->organization->isClosed())
            ->modalIcon(Heroicon::OutlinedCheckCircle)
            ->modalHeading(fn (PlanRequest $record): string => 'Move '.$record->organization->name.' to '.$record->plan->name)
            ->modalDescription('The price applies from the next invoice; agree on it first if the gym has paid for months ahead. New features open at once, and what the plan lacks stays until the time already invoiced ends.')
            ->modalSubmitActionLabel('Accept and change the plan')
            // Its own negotiated prices were for the plan it leaves.
            ->fillForm(fn (PlanRequest $record): array => [
                ...GymBilling::formStateOf(GymSubscription::of($record->organization)),
                'plan' => $record->plan->isRetired() ? null : $record->platform_plan_id,
                'monthly_price_override' => null,
                'extra_branch_price_override' => null,
            ])
            ->schema(fn (PlanRequest $record): array => GymBilling::termsFields($record->organization, GymSubscription::of($record->organization)))
            ->action(function (PlanRequest $record, array $data, Action $action, HasTable $livewire): void {
                self::orRefuse($action, fn () => $record->accept(GymBilling::termsFrom($data), GymBilling::admin()));

                self::recountTheMenu($livewire);
                Notification::make()->success()->title('Plan changed. The price applies from the next invoice.')->send();
            });
    }

    private static function declineAction(): Action
    {
        return Action::make('decline')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (PlanRequest $record): bool => $record->isWaiting())
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->modalHeading(fn (PlanRequest $record): string => 'Decline '.$record->plan->name.' for '.$record->organization->name.'?')
            ->modalDescription('Its plan stays as it is, and its owners can ask again.')
            ->modalSubmitActionLabel('Decline')
            ->schema([
                Textarea::make('reason')
                    ->label('Why')
                    ->placeholder('Please pay the open invoice first, then ask again.')
                    ->helperText('The owners read this.')
                    ->required()
                    ->maxLength(300),
            ])
            ->action(function (PlanRequest $record, array $data, Action $action, HasTable $livewire): void {
                self::orRefuse($action, fn () => $record->decline(GymBilling::admin(), (string) $data['reason']));

                self::recountTheMenu($livewire);
                Notification::make()->success()->title('Request declined.')->send();
            });
    }

    /**
     * @param  callable(): void  $answer
     */
    private static function orRefuse(Action $action, callable $answer): void
    {
        try {
            $answer();
        } catch (BillingRefused $refused) {
            Notification::make()->danger()->title($refused->getMessage())->send();
            $action->halt();
        }
    }

    /**
     * The menu's number of requests waiting, which only a new page counts again by itself.
     */
    private static function recountTheMenu(HasTable $livewire): void
    {
        if ($livewire instanceof Component) {
            $livewire->dispatch('refresh-sidebar');
        }
    }

    /**
     * The plan each gym on the page is on now, by gym id, looked up once.
     *
     * @return array<int, string>
     */
    private static function planNamesOf(HasTable $livewire): array
    {
        return once(function () use ($livewire): array {
            $gyms = [];

            foreach (Tables::pageRecords($livewire) as $request) {
                if ($request instanceof PlanRequest) {
                    $gyms[] = $request->organization;
                }
            }

            return array_map(fn (GymSubscription $subscription): string => $subscription->plan->name, app(GymBills::class)->subscriptionsOf($gyms));
        });
    }
}
