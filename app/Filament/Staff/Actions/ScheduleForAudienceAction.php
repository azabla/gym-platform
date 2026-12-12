<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Audiences\AudienceMembers;
use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Exceptions\ScheduledOfferRefused;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Resources\ScheduledOffers\ScheduledOfferResource;
use App\Filament\Staff\Support\Dates;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Schedule an offer for a saved audience (ADR 0065): who gets a code is
 * worked out when it goes, so it reaches whoever is in the audience then.
 * An audience past 500 members now is refused; past 500 when it goes, the
 * offer isn't given and whoever scheduled it is told.
 */
class ScheduleForAudienceAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'scheduleForAudience';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Schedule for an audience'))
            ->icon(Heroicon::OutlinedUserGroup)
            ->modalIcon(Heroicon::OutlinedGift)
            ->modalHeading(__('An offer for an audience'))
            ->modalDescription(__('Each member in the audience when it goes gets their own code.'))
            ->visible(fn (): bool => Gate::allows('create', ScheduledOffer::class) && Gate::allows('viewAny', Audience::class))
            ->fillForm(fn (): array => GivePromoCodeAction::defaults())
            ->schema([
                Section::make(__('Audience'))
                    ->description(__('Who is in it is worked out when the offer goes.'))
                    ->icon(Heroicon::OutlinedUserGroup)
                    ->schema([
                        Select::make('audience_id')->label(__('Audience'))
                            ->required()
                            ->native(false)
                            ->live()
                            ->options(fn (): array => Audience::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->helperText(fn (Get $get): ?string => self::countOf($get('audience_id'))),
                    ]),
                ...GivePromoCodeAction::fields(offerRequired: true),
                Section::make(__('When'))
                    ->description(__('In the gym\'s time zone. It is given within a minute of this time.'))
                    ->icon(Heroicon::OutlinedClock)
                    ->schema([ScheduledOfferResource::giveAtField()->required()]),
            ])
            ->action(function (array $data, Action $action): void {
                GivePromoCodeAction::haltUnlessItCoversSomething($data, $action);
                $staff = app(CurrentStaff::class)->get();
                $audience = Audience::query()->findOrFail((int) $data['audience_id']);

                try {
                    $scheduled = ScheduledOffer::scheduleFor(
                        $staff,
                        $audience,
                        AudienceMembers::of($audience, $staff)->count(),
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
                    ->title(__('Scheduled for :audience at :when.', [
                        'audience' => $audience->name,
                        'when' => Dates::asDateTime($scheduled->organization->timezone)($scheduled->send_at),
                    ]))
                    ->body(__('Change or cancel it under Scheduled offers until then.'))
                    ->send();
            });
    }

    /**
     * "42 members are in it now."
     */
    private static function countOf(mixed $audienceId): ?string
    {
        $audience = is_numeric($audienceId) ? Audience::query()->find((int) $audienceId) : null;

        if ($audience === null) {
            return null;
        }

        return trans_choice('{0} No member is in it now.|{1} 1 member is in it now.|[2,*] :count members are in it now.', AudienceMembers::of($audience, app(CurrentStaff::class)->get())->count());
    }
}
