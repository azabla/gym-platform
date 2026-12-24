<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\PaymentAgreements;

use App\Domains\Billing\Balances\AgreementStanding;
use App\Domains\Billing\Enums\AgreementStatus;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\TrainingPack;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\ClassPasses\ClassPassResource;
use App\Filament\Staff\Resources\Memberships\MembershipResource;
use App\Filament\Staff\Resources\PaymentAgreements\Pages\ListPaymentAgreements;
use App\Filament\Staff\Resources\TrainingPacks\TrainingPackResource;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * What members agreed to pay in parts (ADR 0077): what it is for, what is
 * late and when the next part is due. A row opens the sale's page, where
 * the parts are and where they are paid, changed or ended. Staff limited to
 * some branches see those of their branches.
 */
class PaymentAgreementResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = PaymentAgreement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?int $navigationSort = 3;

    /**
     * How the current page's agreements stand, keyed by agreement id.
     *
     * @var array{key: string, standings: array<int, AgreementStanding>}|null
     */
    private static ?array $page = null;

    public static function getModelLabel(): string
    {
        return __('agreement to pay in parts');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Agreed parts');
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedCalendarDays, __('Nobody pays in parts here'), __('Choose Agree parts on a membership\'s, training\'s or class pass\'s page, or change the filters.'))
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['parts', 'member.homeBranch', 'membership.plan', 'trainingPack.package', 'trainingPack.branch', 'classPass.passType', 'classPass.branch', 'agreedBy.user']))
            ->searchPlaceholder(__('Member name'))
            ->recordUrl(fn (PaymentAgreement $record): string => self::salesPageOf($record))
            ->columns([
                TextColumn::make('member.full_name')->label(__('Member'))
                    ->description(fn (PaymentAgreement $record): string => (string) $record->member?->phone)
                    ->weight(FontWeight::SemiBold)
                    ->searchable(),
                TextColumn::make('for')->label(__('For'))
                    ->state(fn (PaymentAgreement $record): string => $record->saleName())
                    ->description(fn (PaymentAgreement $record): string => self::kinds()[self::kindOf($record)]),
                Tables::badge('status')
                    ->state(fn (PaymentAgreement $record, HasTable $livewire): AgreementStatus => self::standingOf($record, $livewire)->status),
                Tables::money('late', fn (PaymentAgreement $record, HasTable $livewire) => self::standingOf($record, $livewire)->late)
                    ->color(fn (PaymentAgreement $record, HasTable $livewire): string => self::standingOf($record, $livewire)->isLate() ? 'danger' : 'gray'),
                Tables::money('owed', fn (PaymentAgreement $record, HasTable $livewire) => self::standingOf($record, $livewire)->owed),
                TextColumn::make('next_due')->label(__('Next due'))
                    ->state(fn (PaymentAgreement $record, HasTable $livewire): ?string => self::nextDueOf(self::standingOf($record, $livewire)))
                    ->placeholder('—'),
                TextColumn::make('parts_count')->label(__('Parts'))
                    ->state(fn (PaymentAgreement $record): int => $record->parts->count())
                    ->alignCenter()
                    ->toggleable(),
                TextColumn::make('agreed_on')->label(__('Agreed'))
                    ->formatStateUsing(Dates::asDate())
                    ->description(fn (PaymentAgreement $record): string => (string) $record->agreedBy?->user?->name)
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('branch')->label(__('Branch'))
                    ->state(fn (PaymentAgreement $record): string => (string) ($record->trainingPack ?? $record->classPass)?->branch?->name ?: (string) $record->member?->homeBranch?->name)
                    ->badge()
                    ->color('gray')
                    ->toggleable(),
                TextColumn::make('note')->label(__('Note'))->wrap()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('end_reason')->label(__('Why it ended'))->wrap()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options(Badges::options(AgreementStatus::class))
                    ->query(fn (Builder $query, array $data): Builder => self::withStatus($query, $data['value'] ?? null)),
                SelectFilter::make('for')->label(__('For'))
                    ->native(false)
                    ->options(fn (): array => self::kinds())
                    ->query(fn (Builder $query, array $data): Builder => array_key_exists((string) ($data['value'] ?? ''), self::kinds()) ? $query->whereNotNull($data['value'].'_id') : $query),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => is_numeric($data['value'] ?? null) ? self::atBranch($query, (int) $data['value']) : $query),
                SelectFilter::make('member')->label(__('Member'))
                    ->native(false)
                    ->relationship('member', 'full_name')
                    ->searchable(),
                SelectFilter::make('agreed_by')->label(__('Agreed by'))
                    ->native(false)
                    ->relationship('agreedBy', 'id', fn (Builder $query): Builder => $query->with('user'))
                    ->getOptionLabelFromRecordUsing(fn ($record): string => (string) $record->user?->name),
                Tables::dateRange('due', 'due_on', __('Part due'))
                    ->query(fn (Builder $query, array $data): Builder => self::withAPartDue($query, $data)),
                Tables::dateRange('agreed', 'agreed_on', __('Agreed')),
            ]);
    }

    /**
     * Those of the staff member's branches.
     *
     * @return Builder<PaymentAgreement>
     */
    public static function getEloquentQuery(): Builder
    {
        return PaymentAgreement::query()->atBranches(app(CurrentStaff::class)->get()->limitedToBranchIds());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPaymentAgreements::route('/'),
        ];
    }

    /**
     * The page of what is paid in parts, where its payments are taken.
     */
    public static function salesPageOf(PaymentAgreement $agreement): string
    {
        $sale = $agreement->sale();

        return match (true) {
            $sale instanceof TrainingPack => TrainingPackResource::getUrl('view', ['record' => $sale]),
            $sale instanceof ClassPass => ClassPassResource::getUrl('view', ['record' => $sale]),
            default => MembershipResource::getUrl('view', ['record' => $sale]),
        };
    }

    /**
     * What can be paid in parts, by the name of its column without "_id".
     *
     * @return array<string, string>
     */
    private static function kinds(): array
    {
        return [
            'membership' => __('Membership'),
            'training_pack' => __('Personal training'),
            'class_pass' => __('Class pass'),
        ];
    }

    private static function kindOf(PaymentAgreement $agreement): string
    {
        return match (true) {
            $agreement->training_pack_id !== null => 'training_pack',
            $agreement->class_pass_id !== null => 'class_pass',
            default => 'membership',
        };
    }

    private static function nextDueOf(AgreementStanding $standing): ?string
    {
        $next = $standing->nextPart();

        return $next === null ? null : Dates::short($next->part->due_on);
    }

    /**
     * @param  Builder<PaymentAgreement>  $query
     * @return Builder<PaymentAgreement>
     */
    private static function withStatus(Builder $query, mixed $value): Builder
    {
        $status = AgreementStatus::tryFrom((string) $value);

        return $status === null ? $query : $query->withStatusOn($status, self::today());
    }

    /**
     * @param  Builder<PaymentAgreement>  $query
     * @return Builder<PaymentAgreement>
     */
    private static function atBranch(Builder $query, int $branchId): Builder
    {
        return $query->atBranches([$branchId]);
    }

    /**
     * @param  Builder<PaymentAgreement>  $query
     * @param  array<string, mixed>  $data
     * @return Builder<PaymentAgreement>
     */
    private static function withAPartDue(Builder $query, array $data): Builder
    {
        $day = fn (string $key): ?CarbonImmutable => filled($data[$key] ?? null) ? CarbonImmutable::parse((string) $data[$key]) : null;

        return $day('from') === null && $day('to') === null ? $query : $query->withAPartToPayBetween($day('from'), $day('to'));
    }

    /**
     * How an agreement in the list stands, looked up once for the page.
     */
    private static function standingOf(PaymentAgreement $agreement, HasTable $livewire): AgreementStanding
    {
        $agreements = array_values(array_filter(Tables::pageRecords($livewire), fn ($record): bool => $record instanceof PaymentAgreement));
        $key = implode(',', array_map(fn (PaymentAgreement $agreement): int => $agreement->id, $agreements));

        if (self::$page === null || self::$page['key'] !== $key) {
            self::$page = ['key' => $key, 'standings' => PaymentAgreement::standingsOf($agreements, self::today())];
        }

        return self::$page['standings'][$agreement->id] ?? $agreement->standingOn(self::today());
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
