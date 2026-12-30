<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Billing\Models\AgreementLimits;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Shared\Language\Language;
use App\Domains\Shifts\Models\ShiftSettings;
use App\Filament\Staff\Actions\AgreementLimitsAction;
use App\Filament\Staff\Actions\ChooseFeaturesAction;
use App\Filament\Staff\Actions\GymRulesAction;
use App\Filament\Staff\Actions\LateMinutesAction;
use App\Filament\Staff\Actions\PaySettingsAction;
use App\Filament\Staff\Actions\ReferralTermsAction;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Languages;
use App\Filament\Staff\Support\TranslatesItsTitle;
use App\Notifications\PromoCodeGiven;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * The gym's own settings: its name, address in the panel and time zone, and
 * the language its members get texts in unless they chose their own, and
 * the link of its public sign-up page (ADR 0075), what it gives for bringing
 * a friend (ADR 0076), how far receptionists may go when a member pays in
 * parts (ADR 0077), and when staff count as late (ADR 0079). Every staff
 * member sees them; owners change the language and the rest. See ADR
 * 0034.
 */
class GymSettings extends Page
{
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::GymSetup;

    protected static ?int $navigationSort = 7;

    protected static ?string $title = 'Gym settings';

    public static function canAccess(): bool
    {
        return Gate::allows('view', self::gym());
    }

    public function content(Schema $schema): Schema
    {
        $gym = self::gym();
        $terms = ReferralTerms::of($gym);
        $limits = AgreementLimits::of($gym);

        return $schema->components([
            Section::make(__('The gym'))
                ->description(__('Set when the gym joined the platform. Ask the platform to change them.'))
                ->icon(Heroicon::OutlinedBuildingStorefront)
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('name')->label(__('Name'))->state($gym->name)->weight('bold'),
                    TextEntry::make('slug')->label(__('Address in the panel'))->state('/staff/'.$gym->slug)->fontFamily('mono')->copyable(),
                    TextEntry::make('timezone')->label(__('Time zone'))->state($gym->timezone)->icon(Heroicon::OutlinedClock),
                ]),
            self::featuresSection(),
            Section::make(__('Online sign-up'))
                ->description(__('Put this link on your social media or website. Whoever signs up there becomes a lead, and the desk is told.'))
                ->icon(Heroicon::OutlinedLink)
                ->visible(app(Packages::class)->includes(Feature::Leads))
                ->schema([
                    TextEntry::make('join_link')->label(__('Sign-up page'))->state(route('join', $gym->slug))->fontFamily('mono')->copyable(),
                ]),
            Section::make(__('Refer a friend'))
                ->key('refer-a-friend')
                ->headerActions([self::reopening(ReferralTermsAction::make())])
                ->description(__('Every member has an invite code and a link to share. When a friend they sent has paid for their first plan in full, the member gets a promo code.'))
                ->icon(Heroicon::OutlinedGift)
                ->visible(app(Packages::class)->includes(Feature::Offers))
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextEntry::make('reward')->label(__('The member gets'))->state(self::inWords($terms->reward))->placeholder(__('Nothing')),
                    TextEntry::make('welcome')->label(__('The friend gets'))->state(self::inWords($terms->welcome))->placeholder(__('Nothing')),
                ]),
            self::rulesSection('codes', __('How long codes last'), [GymRule::PromoCodeDays, GymRule::WelcomeCodeDays, GymRule::RewardCodeDays])
                ->description(__('Codes already given keep their last day. Staff can choose another when they give one.'))
                ->icon(Heroicon::OutlinedTicket),
            self::rulesSection('bookings', __('Bookings'), [GymRule::ClassCancelHours, GymRule::ClassReminderHours, GymRule::SessionCancelHours, GymRule::SessionReminderHours])
                ->description(__('For everything booked, also before you change it. The desk can cancel at any time.'))
                ->icon(Heroicon::OutlinedCalendar),
            self::rulesSection('fees', __('Fees for cancelling late and not coming'), [GymRule::ClassLateCancelFee, GymRule::ClassNoShowFee, GymRule::SessionLateCancelFee, GymRule::SessionNoShowFee])
                ->description(__('Charged as an invoice by itself. The class or session still counts as before: cancelled late it is given back, and not coming uses it up. What is booked already never costs more than when it was booked.'))
                ->icon(Heroicon::OutlinedReceiptPercent),
            Section::make(__('Paying in parts'))
                ->key('pay-in-parts')
                ->headerActions([self::reopening(AgreementLimitsAction::make())])
                ->description(__('A member can agree with the desk to pay for what they buy in parts, and is reminded of each. Owners and managers can go past these limits.'))
                ->icon(Heroicon::OutlinedCalendarDays)
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextEntry::make('most_parts')->label(__('Receptionists agree at most'))
                        ->state($limits->most_parts === 0 ? __('No parts: owners and managers only') : trans_choice('{1} 1 part|[2,*] :count parts', $limits->most_parts)),
                    TextEntry::make('most_days')->label(__('The last part within'))
                        ->visible($limits->most_parts > 0)
                        ->state(trans_choice('{1} 1 day|[2,*] :count days', $limits->most_days)),
                ]),
            Section::make(__('Shifts'))
                ->key('shifts')
                ->headerActions([self::reopening(LateMinutesAction::make())])
                ->description(__('Staff clock in with the code on the Door screen. Owners and managers are told when someone is late for a shift.'))
                ->icon(Heroicon::OutlinedClock)
                ->visible(app(Packages::class)->includes(Feature::Shifts))
                ->schema([
                    TextEntry::make('late_after')->label(__('Late, or gone early, after'))
                        ->state(trans_choice('{0} Any minute|{1} 1 minute|[2,*] :count minutes', ShiftSettings::of($gym)->late_after_minutes)),
                ]),
            self::rulesSection('leave', __('Leave'), [GymRule::AnnualLeaveDays, GymRule::LeaveYearStarts])
                ->description(__('The days of annual leave everyone has. Give someone another number under Shifts, on Leave.'))
                ->icon(Heroicon::OutlinedSun),
            Section::make(__('Staff pay'))
                ->key('staff-pay')
                ->headerActions([self::reopening(PaySettingsAction::make()->label(__('Change')))])
                ->description(__('What each person is paid is set under Money, on Staff pay.'))
                ->icon(Heroicon::OutlinedWallet)
                ->visible(fn (): bool => Gate::allows('seePay', MonthPay::class) && app(Packages::class)->includes(Feature::StaffPay))
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('takes_tax')->label(__('Income tax'))->state(fn (): string => PaySettings::of($gym)->takes_tax ? __('Taken from pay') : __('Not taken')),
                    TextEntry::make('takes_pension')->label(__('Pension'))->state(fn (): string => PaySettings::of($gym)->takes_pension ? __('Taken from pay') : __('Not taken')),
                    TextEntry::make('extra_hours_percent')->label(__('An extra hour is paid at'))->state(fn (): string => PaySettings::of($gym)->extra_hours_percent.'%'),
                ]),
            self::rulesSection('door', __('The door'), [GymRule::CheckInAgainMinutes, GymRule::InsideMinutes])
                ->description(__('Nobody checks out, so how many are inside is an estimate.'))
                ->icon(Heroicon::OutlinedArrowRightEndOnRectangle),
            self::rulesSection('reminders', __('Reminders to members'), [GymRule::MembershipReminderDays, GymRule::MembershipSmsDay, GymRule::MembershipEndedMessage, GymRule::PackReminderDays, GymRule::PackSmsDay, GymRule::DueReminderDays, GymRule::RemindersFromHour])
                ->description(__('By push and in the app, each once. Reminders of what is due also go by SMS to members without the app.'))
                ->icon(Heroicon::OutlinedBellAlert),
            Section::make(__('Messages'))
                ->key('messages')
                ->headerActions([self::reopening(self::messageLanguageAction())])
                ->description(__('The language members get texts in, unless the desk or the members app chose another for them. Pushes and the app\'s inbox follow the language of each member\'s phone.'))
                ->icon(Heroicon::OutlinedLanguage)
                ->schema([
                    TextEntry::make('message_language')
                        ->label(__('Message language'))
                        ->state(Languages::label($gym->messageLanguage()))
                        ->badge()
                        ->color('primary'),
                ]),
        ]);
    }

    /**
     * The gym's numbers in a section, each as people read it, with a button
     * for owners to change them.
     *
     * @param  list<GymRule>  $rules
     */
    private static function rulesSection(string $key, string $heading, array $rules): Section
    {
        $used = array_values(array_filter($rules, fn (GymRule $rule): bool => $rule->isOfUse()));
        $values = GymRules::of(self::gym());

        return Section::make($heading)
            ->key($key)
            ->visible($used !== [])
            ->columns(['default' => 1, 'md' => 2])
            ->headerActions([self::reopening(GymRulesAction::for('change', $rules)->modalHeading($heading))])
            ->schema(array_map(fn (GymRule $rule): TextEntry => TextEntry::make($rule->value)
                ->label(__($rule->label()))
                ->state($rule->inWords($values->getAttribute($rule->value))), $used));
    }

    /**
     * What the gym's platform plan includes, and what its owners switched off.
     */
    private static function featuresSection(): Section
    {
        $packages = app(Packages::class);
        $features = $packages->inPlan()->features;

        return Section::make(__('What the gym uses'))
            ->key('features')
            ->description(__('Switch off what the gym doesn\'t use, and it leaves the menus and the members app. You can switch it on again at any time.'))
            ->icon(Heroicon::OutlinedPuzzlePiece)
            ->visible($features !== [])
            ->columns(['default' => 1, 'md' => 3])
            ->headerActions([self::reopening(ChooseFeaturesAction::make())])
            ->schema(array_map(fn (Feature $feature): TextEntry => TextEntry::make('uses_'.$feature->value)
                ->label(__($feature->label()))
                ->state(match (true) {
                    ! $packages->isHidden($feature) => __('On'),
                    $packages->shows($feature) => __('Off, once this is finished'),
                    default => __('Off'),
                })
                ->badge()
                ->color($packages->isHidden($feature) ? ($packages->shows($feature) ? 'warning' : 'gray') : 'success')
                ->helperText($packages->isHidden($feature) ? implode(', ', $packages->openIn($feature)) : null), $features));
    }

    private static function messageLanguageAction(): Action
    {
        return Action::make('changeMessageLanguage')
            ->label(__('Change'))
            ->color('gray')
            ->modalHeading(__('Change message language'))
            ->icon(Heroicon::OutlinedLanguage)
            ->visible(fn (): bool => Gate::allows('update', self::gym()))
            ->modalIcon(Heroicon::OutlinedLanguage)
            ->modalWidth(Width::Medium)
            ->modalDescription(fn (): string => __('Members now get texts in :language. Members who chose their own language keep it.', ['language' => Languages::label(self::gym()->messageLanguage())]))
            ->fillForm(fn (): array => ['message_language' => self::gym()->messageLanguage()->value])
            ->schema([
                Select::make('message_language')
                    ->label(__('Message language'))
                    ->options(Languages::options())
                    ->native(false)
                    ->required(),
            ])
            ->action(function (array $data): void {
                $language = Language::from((string) $data['message_language']);
                self::gym()->update(['message_language' => $language]);

                Notification::make()->success()->title(__('Members now get texts in :language.', ['language' => Languages::label($language)]))->send();
            });
    }

    /**
     * The page was put together before the change, and so was the menu, so
     * it is opened again.
     */
    private static function reopening(Action $action): Action
    {
        return $action->successRedirectUrl(fn (): string => self::getUrl());
    }

    /**
     * "300.00 ETB off", or null for nothing.
     */
    private static function inWords(?string $discount): ?string
    {
        return $discount === null ? null : __(':discount off', ['discount' => PromoCodeGiven::discountOf($discount)]);
    }

    private static function gym(): Organization
    {
        return app(CurrentOrganization::class)->get();
    }
}
