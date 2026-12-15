<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ScheduledOffers;

use App\Audiences\AudienceMembers;
use App\Domains\Memberships\Enums\ScheduledOfferStatus;
use App\Domains\Memberships\Exceptions\ScheduledOfferRefused;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Actions\GivePromoCodeAction;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Concerns\ShowsGymTime;
use App\Filament\Staff\Resources\RepeatingOffers\RepeatingOfferResource;
use App\Filament\Staff\Resources\ScheduledOffers\Pages\EditScheduledOffer;
use App\Filament\Staff\Resources\ScheduledOffers\Pages\ListScheduledOffers;
use App\Filament\Staff\Resources\ScheduledOffers\Pages\ViewScheduledOffer;
use App\Filament\Staff\Support\AudienceFilters;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Offers to many members scheduled for later (ADR 0064): when each goes,
 * to how many, and how it went. One still scheduled can be changed (its
 * terms and time, not its members) or cancelled. Managers see the offers
 * they scheduled; owners every one.
 */
class ScheduledOfferResource extends Resource
{
    use ShowsGymTime, TranslatesItsLabels;

    protected static ?string $model = ScheduledOffer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::GymSetup;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'offer';

    /**
     * The form to change a scheduled offer: the terms of Give a promo code,
     * and when it goes.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            ...GivePromoCodeAction::fields(offerRequired: true),
            Section::make(__('When'))
                ->description(__('In the gym\'s time zone. It is given within a minute of this time.'))
                ->icon(Heroicon::OutlinedClock)
                ->schema([self::giveAtField()->required()]),
        ])->columns(1);
    }

    /**
     * When the offer goes, in the gym's time zone.
     */
    public static function giveAtField(): DateTimePicker
    {
        return DateTimePicker::make('send_at')
            ->label(__('Give at'))
            ->native(false)
            ->seconds(false)
            ->displayFormat('j M Y, H:i')
            ->timezone(self::gymTimezone())
            ->prefixIcon(Heroicon::OutlinedClock)
            ->helperText(__('Codes start on this day; members are told then.'));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Offer'))
                ->icon(Heroicon::OutlinedGift)
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('offer')->label(__('Offer'))->weight(FontWeight::SemiBold),
                    TextEntry::make('status')->label(__('Status'))
                        ->badge()
                        ->state(fn (ScheduledOffer $record): ScheduledOfferStatus => $record->status())
                        ->formatStateUsing(fn (ScheduledOfferStatus $state): string => Badges::label($state))
                        ->color(fn (ScheduledOfferStatus $state): string => Badges::color($state)),
                    TextEntry::make('send_at')->label(__('Given at'))->formatStateUsing(Dates::asDateTime(self::gymTimezone())),
                    TextEntry::make('discount')->label(__('Discount')),
                    TextEntry::make('ends_on')->label(__('Last day'))->formatStateUsing(Dates::asDate()),
                    TextEntry::make('covers')->label(__('What it covers'))->state(fn (ScheduledOffer $record): string => self::coversOf($record)),
                    TextEntry::make('repeatingOffer.offer')->label(__('Repeating offer'))
                        ->visible(fn (ScheduledOffer $record): bool => $record->repeating_offer_id !== null)
                        ->url(fn (ScheduledOffer $record): ?string => $record->repeating_offer_id === null ? null : RepeatingOfferResource::getUrl('view', ['record' => $record->repeating_offer_id])),
                    TextEntry::make('audience.name')->label(__('Audience'))->placeholder(__('Members chosen'))
                        ->url(fn (ScheduledOffer $record): ?string => $record->audience === null ? null : AudienceFilters::membersUrl($record->audience->audienceRules())),
                    TextEntry::make('outcome')->label(__('Members'))->state(fn (ScheduledOffer $record): string => self::outcomeOf($record, countTheAudience: true)),
                    TextEntry::make('scheduledBy.user.name')->label(__('Scheduled by')),
                    TextEntry::make('note')->label(__('Why it was given'))->placeholder(__('None')),
                ]),
            Section::make(__('Members chosen'))
                ->icon(Heroicon::OutlinedUsers)
                ->visible(fn (ScheduledOffer $record): bool => $record->audience_id === null)
                ->schema([
                    TextEntry::make('members.full_name')->hiddenLabel()->badge()->color('gray'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedGift, __('No scheduled offers'), __('On the Members list, tick members, choose Give a promo code and turn off Give now.'))
            ->defaultSort('send_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('members')->with(['scheduledBy.user', 'audience']))
            ->searchPlaceholder(__('Offer'))
            ->columns([
                TextColumn::make('offer')->label(__('Offer'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (ScheduledOffer $record): string => __(':discount off, until :date', ['discount' => $record->discount, 'date' => Dates::asDate()($record->ends_on)]))
                    ->searchable(),
                Tables::badge('status')
                    ->state(fn (ScheduledOffer $record): ScheduledOfferStatus => $record->status()),
                TextColumn::make('send_at')
                    ->label(__('Given at'))
                    ->formatStateUsing(Dates::asDateTime(self::gymTimezone()))
                    ->description(fn (ScheduledOffer $record): string => $record->send_at->diffForHumans())
                    ->sortable(),
                TextColumn::make('members_count')
                    ->label(__('Members'))
                    ->alignEnd()
                    ->state(fn (ScheduledOffer $record): string => self::outcomeOf($record)),
                TextColumn::make('scheduledBy.user.name')->label(__('Scheduled by'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options(Badges::options(ScheduledOfferStatus::class))
                    ->query(fn (Builder $query, array $data): Builder => match (ScheduledOfferStatus::tryFrom((string) ($data['value'] ?? ''))) {
                        ScheduledOfferStatus::Scheduled => $query->whereNull('sent_at')->whereNull('cancelled_at')->whereNull('not_given_at'),
                        ScheduledOfferStatus::Given => $query->whereNotNull('sent_at'),
                        ScheduledOfferStatus::Cancelled => $query->whereNotNull('cancelled_at'),
                        ScheduledOfferStatus::NotGiven => $query->whereNotNull('not_given_at'),
                        null => $query,
                    }),
                Tables::dateRange('given_at', 'send_at', __('Given at'), isMoment: true),
                SelectFilter::make('scheduled_by_staff_id')->label(__('Scheduled by'))
                    ->native(false)
                    ->relationship('scheduledBy.user', 'name'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()->visible(fn (ScheduledOffer $record): bool => self::canEdit($record)),
                self::cancelAction(),
            ]);
    }

    /**
     * The offers the staff member sees: a manager's own, every one for owners.
     *
     * @return Builder<ScheduledOffer>
     */
    public static function getEloquentQuery(): Builder
    {
        return ScheduledOffer::query()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListScheduledOffers::route('/'),
            'view' => ViewScheduledOffer::route('/{record}'),
            'edit' => EditScheduledOffer::route('/{record}/edit'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Only an offer still scheduled can be changed, by staff the policy lets change it.
     */
    public static function canEdit(Model $record): bool
    {
        return $record instanceof ScheduledOffer && $record->isScheduled() && parent::canEdit($record);
    }

    /**
     * The time chosen on the form, in UTC.
     *
     * @param  array<string, mixed>  $data
     */
    public static function sendAtIn(array $data): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $data['send_at'], 'UTC');
    }

    /**
     * Show a refusal on the form's field it belongs to.
     */
    public static function refusalOnTheForm(ScheduledOfferRefused $refusal): ValidationException
    {
        $field = $refusal->field === 'scheduled_offer' ? 'offer' : $refusal->field;

        return ValidationException::withMessages(['data.'.$field => $refusal->getMessage()]);
    }

    public static function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label(__('Cancel'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->modalHeading(__('Cancel this offer?'))
            ->modalDescription(fn (ScheduledOffer $record): string => trans_choice('{1} No code is given; the member chosen isn\'t told.|[2,*] No code is given; the :count members chosen aren\'t told.', $record->members()->count()))
            ->visible(fn (ScheduledOffer $record): bool => $record->isScheduled() && Gate::allows('update', $record))
            ->action(function (ScheduledOffer $record, Action $action): void {
                if (! $record->cancel()) {
                    Refusals::halt($action, ScheduledOfferRefused::alreadyGoneOut());
                }

                Notification::make()->success()->title(__('Offer cancelled.'))->send();
            });
    }

    /**
     * "Memberships, Personal training".
     */
    private static function coversOf(ScheduledOffer $record): string
    {
        return implode(', ', array_filter([
            $record->covers_plans ? __('Memberships') : null,
            $record->covers_training ? __('Personal training') : null,
            $record->covers_class_passes ? __('Class passes') : null,
        ]));
    }

    /**
     * "120 chosen" or the audience while scheduled (its count on the
     * offer's own page only), "118 given, 2 skipped" once given.
     */
    private static function outcomeOf(ScheduledOffer $record, bool $countTheAudience = false): string
    {
        if ($record->not_given_at !== null) {
            return __(':count in the audience, more than :most', ['count' => (int) $record->not_given_count, 'most' => PromoCode::MOST_MEMBERS_AT_ONCE]);
        }

        if ($record->audience_id !== null && $record->sent_at === null) {
            $audience = $record->audience;

            if ($audience === null) {
                return '—';
            }

            return $countTheAudience
                ? __(':count in :audience now', ['count' => AudienceMembers::of($audience, app(CurrentStaff::class)->get())->count(), 'audience' => $audience->name])
                : __('Audience: :audience', ['audience' => $audience->name]);
        }

        if ($record->sent_at !== null) {
            return __(':given given, :skipped skipped', ['given' => (int) $record->given_count, 'skipped' => (int) $record->skipped_count]);
        }

        return __(':count chosen', ['count' => $record->members_count ?? $record->members()->count()]);
    }
}
