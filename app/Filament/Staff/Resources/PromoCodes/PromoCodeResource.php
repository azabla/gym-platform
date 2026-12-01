<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\PromoCodes;

use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPackage;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\PromoCodes\Pages\CreatePromoCode;
use App\Filament\Staff\Resources\PromoCodes\Pages\EditPromoCode;
use App\Filament\Staff\Resources\PromoCodes\Pages\ListPromoCodes;
use App\Filament\Staff\Support\ActivityHistory;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use App\Http\Requests\Api\V1\PromoCodes\StorePromoCodeRequest;
use App\Insights\OfferResults;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The gym's promo codes, with the API's rules: a code no other has (archived
 * ones included), a discount staff could type at the desk, first and last
 * days, a total number of uses, once per member, and plans a limited manager
 * manages. A used code keeps its text. See ADR 0030.
 */
class PromoCodeResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = PromoCode::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::GymSetup;

    protected static ?int $navigationSort = 2;

    /**
     * The sales of the codes on the page, looked up once (ADR 0064).
     *
     * @var array{key: string, sales: array<int, array{used: int, discount: Money, sold_for: Money, taken: Money}>}|null
     */
    private static ?array $page = null;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Code and discount'))
                    ->description(__('Share the code on Telegram or a poster; members type it in the app, or give it at the desk.'))
                    ->icon(Heroicon::OutlinedTicket)
                    ->columns(2)
                    ->schema([
                        TextEntry::make('given_to')->label(__('Only for'))
                            ->state(fn (?PromoCode $record): string => (string) $record?->member?->full_name)
                            ->helperText(fn (?PromoCode $record): ?string => $record?->note)
                            ->icon(Heroicon::OutlinedUser)
                            ->visible(fn (?PromoCode $record): bool => $record?->isForOneMember() === true)
                            ->columnSpanFull(),
                        TextInput::make('code')->label(__('Code'))
                            ->placeholder(__('NEWYEAR'))
                            ->prefixIcon(Heroicon::OutlinedHashtag)
                            ->required()
                            ->regex(PromoCode::PATTERN)
                            ->extraInputAttributes(['style' => 'text-transform: uppercase'])
                            ->validationMessages(['regex' => __('A code is 3 to 30 letters, digits or dashes, like NEWYEAR or GYM-2027.')])
                            ->helperText(fn (?PromoCode $record): string => $record !== null && $record->usesCount() > 0
                                ? __('It has been used, so its text stays. Archive it and make a new one to change it.')
                                : __('What members type. Capitals don\'t matter.'))
                            ->disabled(fn (?PromoCode $record): bool => $record !== null && $record->usesCount() > 0)
                            ->rules(fn (?PromoCode $record): array => [self::codeNoOtherHas($record)]),
                        TextInput::make('discount')->label(__('Discount'))
                            ->placeholder(__('20% or 500'))
                            ->required()
                            ->maxLength(20)
                            ->live(onBlur: true)
                            ->helperText(fn (Get $get): string => self::exampleOf((string) $get('discount')))
                            ->rules(fn (): array => [self::readableDiscount()]),
                    ]),
                Section::make(__('Limits'))
                    ->description(__('All optional. A code without limits works for everyone, on every plan, until you archive it.'))
                    ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        DatePicker::make('starts_on')->hint(Dates::otherCalendarHint())->live()->label(__('First day'))->native(false)->displayFormat('j M Y')->placeholder(__('Starts now')),
                        DatePicker::make('ends_on')->hint(Dates::otherCalendarHint())->live()->label(__('Last day'))->native(false)->displayFormat('j M Y')->afterOrEqual('starts_on')->placeholder(__('No end')),
                        TextInput::make('max_uses')
                            ->label(__('Total uses'))
                            ->integer()
                            ->suffix(__('uses'))
                            ->minValue(1)
                            ->maxValue(StorePromoCodeRequest::MOST_USES)
                            ->placeholder(__('No limit'))
                            ->helperText(__('For example, the first 50 members.')),
                        Toggle::make('once_per_member')
                            ->label(__('Once per member'))
                            ->helperText(__('Each member can use it once.'))
                            ->default(true)
                            ->inline(false),
                    ]),
                Section::make(__('What it covers'))
                    ->description(__('Memberships, personal training and class passes. Each sale takes the best price, never two discounts together.'))
                    ->icon(Heroicon::OutlinedSquares2x2)
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        Toggle::make('covers_plans')
                            ->label(__('Memberships'))
                            ->default(true)
                            ->live()
                            ->inline(false),
                        Select::make('plan_ids')
                            ->label(__('Plans'))
                            ->multiple()
                            ->native(false)
                            ->visible(fn (Get $get): bool => (bool) $get('covers_plans'))
                            ->options(fn (): array => self::plansTheyManage())
                            ->required(fn (): bool => ! app(CurrentStaff::class)->get()->works_at_all_branches)
                            ->placeholder(__('Every plan'))
                            ->helperText(__('Leave empty for every plan.')),
                        Select::make('training_cover')
                            ->label(__('Personal training'))
                            ->native(false)
                            ->default(Coverage::None->value)
                            ->live()
                            ->options(self::coverageOptions()),
                        Select::make('training_package_ids')
                            ->label(__('Training packages'))
                            ->multiple()
                            ->native(false)
                            ->visible(fn (Get $get): bool => $get('training_cover') === Coverage::Chosen->value)
                            ->required(fn (Get $get): bool => $get('training_cover') === Coverage::Chosen->value)
                            ->options(fn (): array => TrainingPackage::query()->orderBy('name')->pluck('name', 'id')->all()),
                        Select::make('class_passes_cover')
                            ->label(__('Class passes'))
                            ->native(false)
                            ->default(Coverage::None->value)
                            ->live()
                            ->options(self::coverageOptions()),
                        Select::make('class_pass_type_ids')
                            ->label(__('Passes'))
                            ->multiple()
                            ->native(false)
                            ->visible(fn (Get $get): bool => $get('class_passes_cover') === Coverage::Chosen->value)
                            ->required(fn (Get $get): bool => $get('class_passes_cover') === Coverage::Chosen->value)
                            ->options(fn (): array => ClassPassType::query()->orderBy('name')->pluck('name', 'id')->all()),
                    ]),
                ActivityHistory::section(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedTicket, __('No promo codes yet'), __('Make a code such as NEWYEAR for an offer, and share it with members.'))
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['plans', 'member'])->addSelect('promo_codes.*')->selectRaw(PromoCode::USES_SQL.' AS uses_count'))
            ->searchPlaceholder(__('Code'))
            ->columns([
                TextColumn::make('code')->label(__('Code'))
                    ->searchable()
                    ->weight(FontWeight::Bold)
                    ->fontFamily('mono')
                    ->copyable()
                    ->copyMessage(__('Copied')),
                TextColumn::make('member.full_name')->label(__('For'))
                    ->placeholder(__('Everyone'))
                    ->icon(fn (PromoCode $record): ?Heroicon => $record->isForOneMember() ? Heroicon::OutlinedUser : null)
                    ->description(fn (PromoCode $record): ?string => $record->note)
                    ->searchable(),
                TextColumn::make('offer')->label(__('Offer'))
                    ->badge()
                    ->color('info')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('discount')->label(__('Discount'))->badge()->color('primary')->formatStateUsing(fn (string $state): string => __(':discount off', ['discount' => $state])),
                TextColumn::make('status')->label(__('Status'))
                    ->badge()
                    ->state(fn (PromoCode $record): string => self::statusOf($record))
                    ->color(fn (string $state): string => Badges::promoCodeColor($state))
                    ->formatStateUsing(fn (string $state): string => __($state)),
                TextColumn::make('dates')->label(__('Dates'))
                    ->state(fn (PromoCode $record): string => self::datesOf($record))
                    ->color('gray'),
                TextColumn::make('uses')->label(__('Uses'))
                    ->alignEnd()
                    ->weight(FontWeight::Medium)
                    ->state(fn (PromoCode $record): string => $record->max_uses === null
                        ? (string) $record->usesCount()
                        : "{$record->usesCount()} of {$record->max_uses}")
                    ->color(fn (PromoCode $record): string => match (true) {
                        $record->max_uses === null => 'gray',
                        $record->usesCount() >= $record->max_uses => 'danger',
                        $record->usesCount() >= 0.8 * $record->max_uses => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('once_per_member')
                    ->label(__('Per member'))
                    ->formatStateUsing(fn (bool $state): string => $state ? __('Once') : __('Any number'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('plans_list')
                    ->label(__('Plans'))
                    ->badge()
                    ->color(fn (PromoCode $record): string => $record->covers_plans && $record->available_for_all_plans ? 'primary' : 'gray')
                    ->state(fn (PromoCode $record): array => match (true) {
                        ! $record->covers_plans => [__('No plans')],
                        $record->available_for_all_plans => [__('All plans')],
                        default => $record->plans->sortBy('name')->pluck('name')->all(),
                    }),
                TextColumn::make('also_covers')
                    ->label(__('Also covers'))
                    ->badge()
                    ->color('info')
                    ->placeholder(__('Memberships only'))
                    ->state(fn (PromoCode $record): array => array_values(array_filter([
                        $record->training_cover === Coverage::None ? null : ($record->training_cover === Coverage::All ? __('All training') : __('Some training')),
                        $record->class_passes_cover === Coverage::None ? null : ($record->class_passes_cover === Coverage::All ? __('All class passes') : __('Some class passes')),
                    ]))),
                // What the sales made with the code cost, and the money taken on them so far (ADR 0064).
                Tables::money('sold_for', fn (PromoCode $record, HasTable $livewire): Money => self::pageSalesOf($record, $livewire)['sold_for'], __('Sold for'))
                    ->toggleable(),
                Tables::money('taken', fn (PromoCode $record, HasTable $livewire): Money => self::pageSalesOf($record, $livewire)['taken'], __('Taken so far'))
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options(['active' => __('Active'), 'upcoming' => __('Upcoming'), 'ended' => __('Ended'), 'used_up' => __('Used up')])
                    ->query(fn (Builder $query, array $data): Builder => self::withStatus($query, $data['value'] ?? null)),
                SelectFilter::make('plan')->label(__('Plan'))
                    ->native(false)
                    ->options(fn (): array => Plan::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where(fn (Builder $query): Builder => $query
                            ->where('available_for_all_plans', true)
                            ->orWhereHas('plans', fn (Builder $plans): Builder => $plans->whereKey((int) $data['value'])))
                        : $query),
                SelectFilter::make('offer')->label(__('Offer'))
                    ->native(false)
                    ->searchable()
                    ->options(fn (): array => PromoCode::query()->withTrashed()->whereNotNull('offer')->distinct()->orderBy('offer')->pluck('offer', 'offer')->all()),
                TernaryFilter::make('for_one_member')
                    ->label(__('Who can use it'))
                    ->native(false)
                    ->placeholder(__('Any code'))
                    ->trueLabel(__('One member only'))
                    ->falseLabel(__('Everyone'))
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('member_id'),
                        false: fn (Builder $query): Builder => $query->whereNull('member_id'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                TrashedFilter::make()->label(__('Archived'))->native(false),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    /**
     * Archived codes can be found and restored.
     *
     * @return Builder<PromoCode>
     */
    public static function getEloquentQuery(): Builder
    {
        return PromoCode::query()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPromoCodes::route('/'),
            'create' => CreatePromoCode::route('/create'),
            'edit' => EditPromoCode::route('/{record}/edit'),
        ];
    }

    /**
     * Save the code from the form, and its plans: those chosen, or every plan
     * when none are, which a manager limited to some branches may not choose.
     * As PromoCodeController does for the API.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public static function saveCode(PromoCode $promoCode, array $data): PromoCode
    {
        $planIds = array_values(array_map('intval', (array) ($data['plan_ids'] ?? [])));

        if (! Gate::allows('createFor', [PromoCode::class, $planIds === [] ? null : $planIds])) {
            throw ValidationException::withMessages(['data.plan_ids' => __('Choose plans sold only at branches you work at.')]);
        }

        return DB::transaction(function () use ($promoCode, $data, $planIds): PromoCode {
            $staff = app(CurrentStaff::class)->get();

            $promoCode->fill([
                'discount' => trim((string) $data['discount']),
                'starts_on' => $data['starts_on'] ?? null,
                'ends_on' => $data['ends_on'] ?? null,
                'max_uses' => filled($data['max_uses'] ?? null) ? (int) $data['max_uses'] : null,
                'once_per_member' => (bool) ($data['once_per_member'] ?? true),
            ]);

            if (array_key_exists('code', $data)) {
                $promoCode->code = (string) $data['code'];
            }

            if (! $promoCode->exists) {
                $promoCode->organization()->associate($staff->organization_id);
                $promoCode->createdBy()->associate($staff);
            }

            $promoCode->save();

            if ($planIds === []) {
                $promoCode->makeAvailableForAllPlans();
            } else {
                $promoCode->makeAvailableOnlyFor(...Plan::query()->whereKey($planIds)->get()->all());
            }

            $promoCode->forceFill(['covers_plans' => (bool) ($data['covers_plans'] ?? true)])->save();
            $promoCode->coverTraining(Coverage::from((string) ($data['training_cover'] ?? Coverage::None->value)), array_values(array_map('intval', (array) ($data['training_package_ids'] ?? []))));
            $promoCode->coverClassPasses(Coverage::from((string) ($data['class_passes_cover'] ?? Coverage::None->value)), array_values(array_map('intval', (array) ($data['class_pass_type_ids'] ?? []))));

            return $promoCode;
        });
    }

    /**
     * The sales made with the code, at the staff member's branches, from one
     * lookup for the page.
     *
     * @return array{used: int, discount: Money, sold_for: Money, taken: Money}
     */
    private static function pageSalesOf(PromoCode $promoCode, HasTable $livewire): array
    {
        $codes = array_values(array_filter(Tables::pageRecords($livewire), fn ($record): bool => $record instanceof PromoCode));
        $key = implode(',', array_map(fn (PromoCode $code): int => $code->id, $codes));

        if (self::$page === null || self::$page['key'] !== $key) {
            self::$page = ['key' => $key, 'sales' => app(OfferResults::class)->salesOf(
                app(CurrentOrganization::class)->get(),
                array_map(fn (PromoCode $code): int => $code->id, $codes),
                app(CurrentStaff::class)->get()->limitedToBranchIds(),
            )];
        }

        return self::$page['sales'][$promoCode->id] ?? ['used' => 0, 'discount' => Money::zero(), 'sold_for' => Money::zero(), 'taken' => Money::zero()];
    }

    /**
     * @return array<string, string>
     */
    private static function coverageOptions(): array
    {
        return [
            Coverage::None->value => __('None'),
            Coverage::All->value => __('All'),
            Coverage::Chosen->value => __('Chosen ones'),
        ];
    }

    public static function archiveAction(): Action
    {
        return Action::make('archive')->label(__('Archive'))
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Archive this promo code?'))
            ->modalDescription(__('It can\'t be used any more, in the app or at the desk. Memberships sold with it keep their price, and it can be restored.'))
            ->visible(fn (PromoCode $record): bool => ! $record->trashed() && Gate::allows('delete', $record))
            ->action(function (PromoCode $record): void {
                $record->delete();

                Notification::make()->success()->title(__('Promo code archived.'))->send();
            });
    }

    public static function restoreAction(): Action
    {
        return Action::make('restore')->label(__('Restore'))
            ->requiresConfirmation()
            ->visible(fn (PromoCode $record): bool => $record->trashed() && Gate::allows('restore', $record))
            ->action(function (PromoCode $record): void {
                $record->restore();

                Notification::make()->success()->title(__('Promo code restored.'))->send();
            });
    }

    /**
     * Where the code stands today, in the gym's time zone.
     */
    public static function statusOf(PromoCode $promoCode): string
    {
        $today = app(CurrentOrganization::class)->get()->today();
        $uses = $promoCode->usesCount();

        return match (true) {
            $promoCode->trashed() => 'Archived',
            $promoCode->ends_on !== null && $today->greaterThan($promoCode->ends_on) => 'Ended',
            $promoCode->max_uses !== null && $uses >= $promoCode->max_uses => 'Used up',
            $promoCode->starts_on !== null && $today->lessThan($promoCode->starts_on) => 'Upcoming',
            default => 'Active',
        };
    }

    /**
     * Narrow to the codes that stand so today, as statusOf() words it.
     *
     * @param  Builder<PromoCode>  $query
     * @return Builder<PromoCode>
     */
    private static function withStatus(Builder $query, mixed $status): Builder
    {
        $today = app(CurrentOrganization::class)->get()->today()->toDateString();
        $usedUp = 'max_uses IS NOT NULL AND max_uses <= '.PromoCode::USES_SQL;

        return match ($status) {
            'ended' => $query->where('ends_on', '<', $today),
            'used_up' => $query->whereRaw($usedUp),
            'upcoming' => $query->where('starts_on', '>', $today),
            'active' => $query->whereNull('deleted_at')
                ->where(fn (Builder $query): Builder => $query->whereNull('starts_on')->orWhere('starts_on', '<=', $today))
                ->where(fn (Builder $query): Builder => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
                ->whereRaw("NOT ({$usedUp})"),
            default => $query,
        };
    }

    /**
     * What the discount takes off a plan, as an example: "20% off Monthly:
     * 2,000.00 ETB instead of 2,500.00 ETB".
     */
    private static function exampleOf(string $typed): string
    {
        $plan = Plan::query()->where('name', 'Monthly')->first() ?? Plan::query()->orderByDesc('price_minor')->first();

        if ($plan === null || trim($typed) === '') {
            return __('An amount, such as 500, or a percentage, such as 20%.');
        }

        try {
            $price = Discount::parse($typed, 'Example')->appliedTo($plan->price);
        } catch (InvalidDiscount) {
            return __('An amount, such as 500, or a percentage, such as 20%.');
        }

        return __('On :plan: :price instead of :usual.', ['plan' => $plan->name, 'price' => $price->format(), 'usual' => $plan->price->format()]);
    }

    private static function datesOf(PromoCode $promoCode): string
    {
        return match (true) {
            $promoCode->starts_on === null && $promoCode->ends_on === null => __('Any time'),
            $promoCode->starts_on === null => __('Until :date', ['date' => Dates::short($promoCode->ends_on)]),
            $promoCode->ends_on === null => __('From :date', ['date' => Dates::short($promoCode->starts_on)]),
            default => __(':from to :to', ['from' => Dates::short($promoCode->starts_on), 'to' => Dates::short($promoCode->ends_on)]),
        };
    }

    /**
     * The plans on sale that the staff member manages: for a manager limited
     * to some branches, those sold only at their branches (ADR 0023).
     *
     * @return array<int, string>
     */
    private static function plansTheyManage(): array
    {
        $staff = app(CurrentStaff::class)->get();

        return Plan::query()->with('branches')->orderBy('name')->get()
            ->filter(fn (Plan $plan): bool => $staff->worksAtEach($plan->limitedToBranchIds()))
            ->pluck('name', 'id')
            ->all();
    }

    private static function codeNoOtherHas(?PromoCode $ignoring): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignoring): void {
            if (is_string($value) && PromoCode::codeTakenBy($value, $ignoring) !== null) {
                $fail(__('This gym already has this code, perhaps archived. Choose another.'));
            }
        };
    }

    private static function readableDiscount(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            try {
                Discount::parse((string) $value, 'Promo code');
            } catch (InvalidDiscount $exception) {
                $fail(__($exception->text, $exception->values));
            }
        };
    }
}
