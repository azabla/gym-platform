<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainerRate;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\TrainingSessions\TrainingSessionResource;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * A trainer's own earnings (ADR 0052): the sessions they gave in a month,
 * completed or missed, and what each earned at their rate when it was
 * marked. Trainers see this, never the training's price.
 */
class MyEarnings extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Training;

    protected static ?int $navigationSort = 8;

    protected static ?string $title = 'My earnings';

    protected ?string $subheading = 'The sessions you gave in a month and what each earned you, at your pay when it was marked.';

    public static function canAccess(): bool
    {
        return Gate::allows('viewOwn', TrainerRate::class);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedWallet, __('No sessions marked this month'), __('Sessions you mark done or no-show show here with what they earned.'))
            ->query(fn (): Builder => TrainingSession::query()
                ->where('trainer_staff_id', app(CurrentStaff::class)->get()->id)
                ->whereIn('status', TrainingSessionStatus::using())
                ->startingBetween($this->monthStart(), $this->monthStart()->addMonth()))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['member', 'pack.package']))
            ->defaultSort('starts_at', 'desc')
            ->description(fn (): string => $this->totalLine())
            ->columns([
                TextColumn::make('starts_at')->label(__('When'))
                    ->weight(FontWeight::SemiBold)
                    ->formatStateUsing(fn (TrainingSession $record): string => TrainingSessionResource::whenOf($record))
                    ->sortable(),
                TextColumn::make('member.full_name')->label(__('Member')),
                TextColumn::make('pack.package.name')->label(__('Training'))->badge()->color('primary'),
                Tables::badge('status'),
                Tables::money('earned', fn (TrainingSession $record): Money => $record->earned() ?? Money::zero(), __('Earned'))
                    ->color('success'),
            ])
            ->filters([
                SelectFilter::make('month')->label(__('Month'))
                    ->native(false)
                    ->options(fn (): array => self::monthOptions())
                    ->default(self::today()->format('Y-m'))
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query): Builder => $query),
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options([
                        TrainingSessionStatus::Done->value => __('Completed'),
                        TrainingSessionStatus::NoShow->value => __('No-show'),
                    ]),
            ]);
    }

    /**
     * "Earned 2,400.00 ETB for 10 sessions in November 2026."
     */
    private function totalLine(): string
    {
        $earnings = TrainingSession::earningsBetween($this->monthStart(), $this->monthStart()->addMonth())[app(CurrentStaff::class)->get()->id]
            ?? ['completed' => 0, 'no_shows' => 0, 'earned' => Money::zero()];
        $sessions = $earnings['completed'] + $earnings['no_shows'];

        return trans_choice('{0} No sessions marked in :month.|{1} Earned :amount for 1 session in :month.|[2,*] Earned :amount for :count sessions in :month.', $sessions, [
            'amount' => $earnings['earned']->format(),
            'month' => Dates::month($this->monthDay()),
        ]);
    }

    /**
     * The first moment of the month chosen, where the gym is.
     */
    private function monthStart(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->monthDay()->toDateString(), app(CurrentOrganization::class)->get()->timezone);
    }

    private function monthDay(): CarbonImmutable
    {
        $month = $this->tableFilters['month']['value'] ?? null;

        return is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month) === 1
            ? CarbonImmutable::parse("{$month}-01")
            : self::today()->startOfMonth();
    }

    /**
     * This month and the eleven before it, newest first.
     *
     * @return array<string, string>
     */
    private static function monthOptions(): array
    {
        $options = [];
        $month = self::today()->startOfMonth();

        for ($i = 0; $i < 12; $i++) {
            $options[$month->format('Y-m')] = Dates::month($month);
            $month = $month->subMonth();
        }

        return $options;
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
