<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Members\Referrals;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Exceptions\ReferralRefused;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\PhoneNumber\Exceptions\InvalidPhoneNumber;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Support\Dates;
use App\Http\Controllers\JoinController;
use App\Notifications\PromoCodeGiven;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Refer a friend on the panel (ADR 0076): the Sent by field, a member's
 * invite code, link, friends and rewards on their page, and recording who
 * sent them afterwards, until they have had a real plan.
 */
final class MemberReferrals
{
    /**
     * The member who sent someone, found by invite code, name or phone,
     * anywhere in the gym: a friend may join at another branch.
     */
    public static function field(): Select
    {
        return Select::make('referred_by_member_id')
            ->label(__('Sent by'))
            ->visible(fn (): bool => app(Packages::class)->includes(Feature::Offers))
            ->native(false)
            ->placeholder(__('Nobody'))
            ->helperText(__('The member who sent them, if one did. Search by invite code, name or phone.'))
            ->searchable()
            ->getSearchResultsUsing(self::search(...))
            ->getOptionLabelUsing(fn (mixed $value): ?string => Member::query()->find($value)?->full_name);
    }

    /**
     * The field on the form that registers a member, refusing there what
     * recording it would.
     */
    public static function fieldForANewMember(): Select
    {
        return self::field()->rules(fn (Get $get): array => [self::maySend($get('phone'))]);
    }

    public static function section(): Section
    {
        return Section::make(__('Refer a friend'))
            ->description(__('They share the link or the code, or a friend names them at the desk.'))
            ->icon(Heroicon::OutlinedGift)
            ->columns(['default' => 1, 'md' => 3])
            ->collapsible()
            ->visible(fn (Member $record): bool => $record->referral_code !== null
                && ($record->referred_by_member_id !== null || self::termsAreOn() || Referrals::countsFor($record)['sent'] > 0))
            ->schema([
                TextEntry::make('referral_code')->label(__('Invite code'))->fontFamily('mono')->copyable()->copyMessage(__('Copied')),
                TextEntry::make('invite_link')->label(__('Invite link'))
                    ->state(fn (Member $record): string => JoinController::inviteLinkOf($record, app(CurrentOrganization::class)->get()))
                    ->fontFamily('mono')
                    ->copyable()
                    ->copyMessage(__('Copied'))
                    // The page it opens is part of leads.
                    ->visible(fn (): bool => app(Packages::class)->includes(Feature::Leads))
                    ->columnSpan(['md' => 2]),
                TextEntry::make('sent_by')->label(__('Sent by'))
                    ->state(fn (Member $record): ?string => $record->referredBy?->full_name)
                    ->placeholder(__('Nobody'))
                    ->helperText(fn (Member $record): ?string => $record->referred_at === null ? null : Dates::short(self::dayOf($record->referred_at)))
                    ->url(fn (Member $record): ?string => $record->referredBy !== null && ! $record->referredBy->trashed()
                        ? MemberResource::getUrl('view', ['record' => $record->referredBy])
                        : null),
                TextEntry::make('friends')->label(__('Friends they sent'))
                    ->state(fn (Member $record): string => __(':sent sent, :joined joined', Referrals::countsFor($record))),
                TextEntry::make('rewards')->label(__('Codes earned'))
                    ->state(fn (Member $record): array => self::rewardLinesOf($record))
                    ->placeholder(__('None yet'))
                    ->listWithLineBreaks(),
            ]);
    }

    public static function setAction(): Action
    {
        return Action::make('setReferrer')
            ->label(__('Set who sent them'))
            ->icon(Heroicon::OutlinedGift)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedGift)
            ->modalDescription(fn (Member $record): string => __('The member who told :name about the gym. Set it before their first plan; it can\'t be changed afterwards.', ['name' => $record->full_name]))
            ->visible(fn (Member $record): bool => app(Packages::class)->includes(Feature::Offers) && ! $record->trashed() && ! $record->isBeingErased()
                && Gate::allows('update', $record) && Referrals::canStillBeSent($record))
            ->schema([
                self::field()->required(),
            ])
            ->action(function (array $data, Member $record, Action $action): void {
                $referrer = Member::query()->findOrFail((int) $data['referred_by_member_id']);

                try {
                    Referrals::recordFor($record, $referrer);
                } catch (ReferralRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__(':member sent :friend.', ['member' => $referrer->full_name, 'friend' => $record->full_name]))->send();
            });
    }

    /**
     * @return array<int, string>
     */
    private static function search(string $search): array
    {
        $byCode = Member::findByReferralCode($search);

        return Member::query()->search($search)->limit(20)->get()
            ->when($byCode !== null, fn ($members) => $members->prepend($byCode)->unique('id'))
            ->mapWithKeys(fn (Member $member): array => [$member->id => "{$member->full_name} · {$member->phone}"])
            ->all();
    }

    private static function maySend(mixed $phone): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($phone): void {
            $referrer = is_numeric($value) ? Member::query()->find((int) $value) : null;

            try {
                $friendsPhone = PhoneNumber::of(is_string($phone) ? $phone : '')->e164;
            } catch (InvalidPhoneNumber) {
                return;
            }

            $refusal = $referrer === null ? null : Referrals::refusalToRecord($friendsPhone, $referrer);

            if ($refusal !== null) {
                $fail($refusal->getMessage());
            }
        };
    }

    /**
     * "GIFT-7K2QXM: 300.00 ETB off, until 24 Mar 2027 (used)", newest first.
     *
     * @return list<string>
     */
    private static function rewardLinesOf(Member $member): array
    {
        $lines = [];

        foreach (Referrals::rewardsOf($member)->withUsesCount()->orderByDesc('id')->limit(10)->get() as $code) {
            $line = $code->code.': '.($code->ends_on === null
                ? __(':discount off', ['discount' => PromoCodeGiven::discountOf($code->discount)])
                : __(':discount off, until :date', ['discount' => PromoCodeGiven::discountOf($code->discount), 'date' => Dates::short($code->ends_on)]));
            $lines[] = $code->usesCount() > 0 ? $line.' ('.__('used').')' : $line;
        }

        return $lines;
    }

    private static function termsAreOn(): bool
    {
        return ReferralTerms::of(app(CurrentOrganization::class)->get())->areOn();
    }

    private static function dayOf(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(app(CurrentOrganization::class)->get()->timezone)->toDateString();
    }
}
