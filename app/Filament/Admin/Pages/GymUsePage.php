<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Dashboards\GymFigures;
use App\Dashboards\GymsAtALimit;
use App\Dashboards\GymsUse;
use App\Domains\Notifications\Sms\GymSmsCounts;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Admin\Resources\Gyms\GymResource;
use App\Filament\Staff\Support\Tables;
use App\Notifications\GymSmsAllowance;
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
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * How much each open gym uses the platform, for every platform admin (ADR
 * 0083): members, check-ins against the month before, SMS, its last activity and
 * how near it is to its plan's limits. Counts only, never names or money.
 *
 * @phpstan-import-type Figures from GymFigures
 */
class GymUsePage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Use';

    protected static ?string $title = 'How gyms use it';

    protected static ?string $slug = 'use';

    protected ?string $subheading = 'Open gyms, in counts only. Check-ins are members let in, where the gym is.';

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedChartBar, 'No gyms here', 'No open gym matches the filters.')
            ->query(Organization::query()->whereNull('closed_at'))
            ->defaultSort('name')
            ->searchPlaceholder('Gym name or slug')
            ->recordUrl(fn (Organization $record): string => GymResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('name')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Organization $record): ?string => $record->isSuspended() ? 'Paused' : null)
                    ->searchable(['name', 'slug'])
                    ->sortable(),
                TextColumn::make('members')
                    ->state(fn (Organization $record, HasTable $livewire): int => self::figuresOf($livewire)[(int) $record->getKey()]['members'])
                    ->numeric()
                    ->alignEnd(),
                TextColumn::make('valid_memberships')
                    ->label('Valid memberships')
                    ->state(fn (Organization $record, HasTable $livewire): int => self::figuresOf($livewire)[(int) $record->getKey()]['valid_memberships'])
                    ->numeric()
                    ->alignEnd(),
                TextColumn::make('check_ins')
                    ->label('Check-ins, last 30 days')
                    ->state(fn (Organization $record, HasTable $livewire): int => self::checkInsOf($livewire)[(int) $record->getKey()]['last_30_days'])
                    ->numeric()
                    ->alignEnd(),
                TextColumn::make('change')
                    ->label('Against the 30 days before')
                    ->state(fn (Organization $record, HasTable $livewire): string => self::changeOf(self::checkInsOf($livewire)[(int) $record->getKey()]))
                    ->badge()
                    ->color(fn (string $state): string => match (true) {
                        str_starts_with($state, '+') => 'success',
                        str_starts_with($state, '−') => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('sms')
                    ->label('SMS this month')
                    ->state(fn (Organization $record, HasTable $livewire): int => self::smsOf($livewire)[(int) $record->getKey()]['sent'])
                    ->description(fn (Organization $record, HasTable $livewire): ?string => self::smsOf($livewire)[(int) $record->getKey()]['held'] === 0 ? null : number_format(self::smsOf($livewire)[(int) $record->getKey()]['held']).' held')
                    ->numeric()
                    ->alignEnd(),
                TextColumn::make('last_activity')
                    ->state(fn (Organization $record, HasTable $livewire): ?CarbonImmutable => self::figuresOf($livewire)[(int) $record->getKey()]['last_activity'])
                    ->since()
                    ->placeholder('Nothing yet')
                    ->color('gray'),
                TextColumn::make('near_a_limit')
                    ->label('Near a limit')
                    ->state(fn (Organization $record, HasTable $livewire): array => self::limitsNearedBy($livewire)[(int) $record->getKey()] ?? [])
                    ->badge()
                    ->color('warning')
                    ->listWithLineBreaks()
                    ->placeholder('—'),
            ])
            ->filters([
                Filter::make('gone_quiet')
                    ->label('Gone quiet: nobody let in for '.GymsUse::QUIET_DAYS.' days')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => app(GymsUse::class)->whereGoneQuiet($query)),
                Filter::make('near_a_limit')
                    ->label('Near a limit of its plan: '.GymsAtALimit::NEAR.'% or more')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereKey(app(GymsAtALimit::class)->ids(GymsAtALimit::NEAR))),
            ]);
    }

    /**
     * "+20%", "−35%", "Same", or "New" when there were none before.
     *
     * @param  array{last_30_days: int, days_before: int}  $checkIns
     */
    private static function changeOf(array $checkIns): string
    {
        $before = $checkIns['days_before'];
        $now = $checkIns['last_30_days'];

        if ($before === 0) {
            return $now === 0 ? 'None' : 'New';
        }

        $percent = (int) round(($now - $before) * 100 / $before);

        return match (true) {
            $percent > 0 => '+'.number_format($percent).'%',
            $percent < 0 => '−'.abs($percent).'%',
            default => 'Same',
        };
    }

    /**
     * @return array<int, Figures>
     */
    private static function figuresOf(HasTable $livewire): array
    {
        return once(fn (): array => app(GymFigures::class)->of(self::gymsOnThePage($livewire)));
    }

    /**
     * @return array<int, array{last_30_days: int, days_before: int}>
     */
    private static function checkInsOf(HasTable $livewire): array
    {
        return once(fn (): array => app(GymsUse::class)->checkInsOf(self::gymsOnThePage($livewire)));
    }

    /**
     * @return array<int, array{sent: int, held: int}>
     */
    private static function smsOf(HasTable $livewire): array
    {
        return once(fn (): array => GymSmsCounts::of(collect(self::gymsOnThePage($livewire))
            ->mapWithKeys(fn (Organization $gym): array => [(int) $gym->getKey() => GymSmsAllowance::monthOf($gym)])->all()));
    }

    /**
     * @return array<int, list<string>>
     */
    private static function limitsNearedBy(HasTable $livewire): array
    {
        return once(fn (): array => app(GymsAtALimit::class)->among(self::gymsOnThePage($livewire), self::figuresOf($livewire), GymsAtALimit::NEAR));
    }

    /**
     * @return list<Organization>
     */
    private static function gymsOnThePage(HasTable $livewire): array
    {
        return array_values(array_filter(Tables::pageRecords($livewire), fn (object $gym): bool => $gym instanceof Organization));
    }
}
