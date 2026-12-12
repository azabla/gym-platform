<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Exceptions\ScheduledOfferRefused;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Notifications\Enums\PushApp;
use App\Domains\Notifications\Models\PushToken;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Resources\ScheduledOffers\ScheduledOfferResource;
use App\Filament\Staff\Support\Dates;
use Carbon\CarbonImmutable;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Give the chosen members one offer (ADR 0062): each their own promo code
 * on the same terms, under the offer's name, and each told theirs. Up to
 * 500 at once; members being erased, archived or at branches the staff
 * member doesn't work at are skipped. Filter the members list first, such
 * as To win back, then choose them. With Give now off, it is scheduled for
 * the time chosen instead (ADR 0064).
 */
class GiveOfferAction extends BulkAction
{
    public static function getDefaultName(): ?string
    {
        return 'giveOffer';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Give a promo code'))
            ->icon(Heroicon::OutlinedGift)
            ->modalIcon(Heroicon::OutlinedGift)
            ->modalHeading(__('One offer, a code for each member'))
            ->modalDescription(fn (BulkAction $action): string => self::summaryOf(self::membersIn($action->getSelectedRecordsQuery()->get())))
            ->visible(fn (): bool => Gate::allows('create', PromoCode::class))
            ->deselectRecordsAfterCompletion()
            ->fillForm(fn (): array => [...GivePromoCodeAction::defaults(), 'give_now' => true])
            ->schema([
                ...GivePromoCodeAction::fields(offerRequired: true),
                Section::make(__('When'))
                    ->description(__('Now, or at a time you choose; until then it can be changed or cancelled under Scheduled offers.'))
                    ->icon(Heroicon::OutlinedClock)
                    ->schema([
                        Toggle::make('give_now')->label(__('Give now'))
                            ->helperText(__('Turn off to choose a time.'))
                            ->live(),
                        ScheduledOfferResource::giveAtField()
                            ->required(fn (Get $get): bool => ! $get('give_now'))
                            ->visible(fn (Get $get): bool => ! $get('give_now')),
                    ])->columns(2),
            ])
            ->action(function (array $data, Collection $records, BulkAction $action): void {
                if ($records->count() > PromoCode::MOST_MEMBERS_AT_ONCE) {
                    Notification::make()->danger()->title(__('An offer goes to at most :count members at once. Choose fewer.', ['count' => PromoCode::MOST_MEMBERS_AT_ONCE]))->send();
                    $action->halt();

                    return;
                }

                GivePromoCodeAction::haltUnlessItCoversSomething($data, $action);

                if (! (bool) ($data['give_now'] ?? true)) {
                    self::schedule($data, $records, $action);

                    return;
                }

                $result = PromoCode::giveToEach(
                    self::membersIn($records),
                    (string) $data['offer'],
                    (string) $data['discount'],
                    app(CurrentStaff::class)->get(),
                    GivePromoCodeAction::today(),
                    endsOn: CarbonImmutable::parse((string) $data['ends_on']),
                    coversPlans: (bool) $data['covers_plans'],
                    training: (bool) $data['covers_training'] ? Coverage::All : Coverage::None,
                    classPasses: (bool) $data['covers_class_passes'] ? Coverage::All : Coverage::None,
                    note: filled($data['note'] ?? null) ? (string) $data['note'] : null,
                );

                Notification::make()->success()
                    ->title(trans_choice('{1} 1 member was given a code.|[2,*] :count members were given a code.', count($result['given'])))
                    ->body($result['skipped'] > 0 ? trans_choice('{1} 1 member was skipped.|[2,*] :count members were skipped.', $result['skipped']) : null)
                    ->send();
            });
    }

    /**
     * Schedule the offer for the time chosen, for the members ticked.
     *
     * @param  array<string, mixed>  $data
     * @param  Collection<int, Model>  $records
     */
    private static function schedule(array $data, Collection $records, BulkAction $action): void
    {
        try {
            $scheduled = ScheduledOffer::schedule(
                app(CurrentStaff::class)->get(),
                self::membersIn($records),
                ScheduledOfferResource::sendAtIn($data),
                (string) $data['offer'],
                (string) $data['discount'],
                CarbonImmutable::parse((string) $data['ends_on']),
                coversPlans: (bool) $data['covers_plans'],
                coversTraining: (bool) $data['covers_training'],
                coversClassPasses: (bool) $data['covers_class_passes'],
                note: filled($data['note'] ?? null) ? (string) $data['note'] : null,
            );
        } catch (ScheduledOfferRefused $refusal) {
            Refusals::halt($action, $refusal);
        }

        Notification::make()->success()
            ->title(trans_choice('{1} Scheduled: 1 member gets a code at :when.|[2,*] Scheduled: :count members get a code at :when.', count(self::membersIn($records)), [
                'when' => Dates::asDateTime($scheduled->organization->timezone)($scheduled->send_at),
            ]))
            ->body(__('Change or cancel it under Scheduled offers until then.'))
            ->send();
    }

    /**
     * The members among the records chosen.
     *
     * @param  iterable<mixed>  $records
     * @return list<Member>
     */
    private static function membersIn(iterable $records): array
    {
        $members = [];

        foreach ($records as $record) {
            if ($record instanceof Member) {
                $members[] = $record;
            }
        }

        return $members;
    }

    /**
     * "120 members get a code, 30 of them by SMS; 2 are skipped."
     *
     * @param  list<Member>  $chosen
     */
    private static function summaryOf(array $chosen): string
    {
        $members = new Collection($chosen);
        $staff = app(CurrentStaff::class)->get();
        $receiving = $members->filter(fn (Member $member): bool => PromoCode::mayReceive($member, $staff));
        $phonesWithTheApp = User::query()
            ->whereIn('phone', $receiving->pluck('phone')->all())
            ->whereIn('id', PushToken::query()->where('app', PushApp::Members->value)->select('user_id'))
            ->pluck('phone')
            ->all();
        $bySms = $receiving->reject(fn (Member $member): bool => in_array((string) $member->getAttribute('phone'), array_map('strval', $phonesWithTheApp), true))->count();
        $skipped = $members->count() - $receiving->count();

        return implode(' ', array_filter([
            trans_choice('{0} No member gets a code.|{1} 1 member gets their own code.|[2,*] :count members get their own code.', $receiving->count()),
            $bySms > 0 ? trans_choice('{1} 1 has no app and is told by SMS.|[2,*] :count have no app and are told by SMS.', $bySms) : null,
            $skipped > 0 ? trans_choice('{1} 1 is skipped: archived, being erased or at another branch.|[2,*] :count are skipped: archived, being erased or at another branch.', $skipped) : null,
            $members->count() > PromoCode::MOST_MEMBERS_AT_ONCE ? __('That is more than :count; choose fewer.', ['count' => PromoCode::MOST_MEMBERS_AT_ONCE]) : null,
        ]));
    }
}
