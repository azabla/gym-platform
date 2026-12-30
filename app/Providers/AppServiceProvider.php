<?php

namespace App\Providers;

use App\Dashboards\PackageUse;
use App\Domains\Attendance\Access\CheckInsAsVisits;
use App\Domains\Attendance\DoorList\DoorListSigner;
use App\Domains\Billing\Models\AgreementLimits;
use App\Domains\Billing\Models\CashCount;
use App\Domains\Billing\Models\CashHandover;
use App\Domains\Billing\Models\Charge;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\MissedFee;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Classes\Calendar\ClassesOnTheCalendar;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Visits\ClassesAsVisits;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\SignIns;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Visits\Visits;
use App\Domains\Notifications\Push\FcmPushSender;
use App\Domains\Notifications\Push\LogPushSender;
use App\Domains\Notifications\Push\PushSender;
use App\Domains\Notifications\Sms\AfroMessageSmsSender;
use App\Domains\Notifications\Sms\LogSmsSender;
use App\Domains\Notifications\Sms\SmsAllowance;
use App\Domains\Notifications\Sms\SmsSender;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchRules;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\GymUse;
use App\Domains\Organizations\Packages\IncludedInPlan;
use App\Domains\Organizations\Pay\SessionEarnings;
use App\Domains\Organizations\Pay\WorkedHours;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Organizations\Tenancy\CurrentSupportVisit;
use App\Domains\Organizations\Trainers\TrainerCalendar;
use App\Domains\Organizations\Trainers\TrainersTimeOff;
use App\Domains\Organizations\Trainers\TrainerWeeks;
use App\Domains\Payroll\Models\AuthorityPayment;
use App\Domains\Payroll\Models\BankFile;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\RepeatingAmount;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\PlatformBilling\PackageOfSubscription;
use App\Domains\Shared\PhoneNumber\Exceptions\InvalidPhoneNumber;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Domains\Shifts\Standings\HoursForPay;
use App\Domains\Training\Calendar\TimeOffOfTrainers;
use App\Domains\Training\Calendar\TrainerHoursAsWeeks;
use App\Domains\Training\Calendar\TrainingOnTheCalendar;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Domains\Training\Pay\EarningsForPay;
use App\Filament\Staff\Support\PackageAbilities;
use App\Filament\Staff\Support\SupportAccess;
use App\Http\ApiDocs\DocumentTheGymInThePath;
use App\Insights\Insight;
use App\Notifications\GymSmsAllowance;
use Carbon\Translator as CarbonTranslator;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Auth\Access\Response;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->sendTextMessagesWithTheConfiguredDriver();
        $this->sendPushesWithTheConfiguredDriver();
        $this->signDoorListsWithTheConfiguredKey();
        $this->putEverythingThatBooksTrainersOnTheirCalendar();
    }

    /**
     * The trainer calendar hears from personal training and group classes,
     * so neither books a trainer the other has taken. See ADR 0056.
     */
    private function putEverythingThatBooksTrainersOnTheirCalendar(): void
    {
        // Visits of visit packs are counted from check-ins and classes (ADR 0063).
        $this->app->bind(Visits::class, fn (): Visits => new Visits([
            new CheckInsAsVisits,
            new ClassesAsVisits,
        ]));

        $this->app->bind(TrainerCalendar::class, fn (): TrainerCalendar => new TrainerCalendar([
            new TrainingOnTheCalendar,
            new ClassesOnTheCalendar,
        ]));

        // Trainers' hours are their shifts (ADR 0079).
        $this->app->bind(TrainerWeeks::class, TrainerHoursAsWeeks::class);

        // And their time off counts as leave (ADR 0085).
        $this->app->bind(TrainersTimeOff::class, TimeOffOfTrainers::class);

        // Staff pay is worked out from hours and session earnings (ADR 0080).
        $this->app->bind(WorkedHours::class, HoursForPay::class);
        $this->app->bind(SessionEarnings::class, EarningsForPay::class);

        // What a gym may use comes from its platform plan (ADR 0081).
        $this->app->bind(IncludedInPlan::class, PackageOfSubscription::class);
        $this->app->bind(GymUse::class, PackageUse::class);

        // Which gym a text is counted on (ADR 0084).
        $this->app->bind(SmsAllowance::class, GymSmsAllowance::class);
    }

    /**
     * Door lists for offline scanning are signed with DOOR_LIST_SIGNING_KEY.
     * See ADR 0038.
     */
    private function signDoorListsWithTheConfiguredKey(): void
    {
        $this->app->bind(DoorListSigner::class, fn (): DoorListSigner => new DoorListSigner(
            is_string(config('services.door_list.signing_key')) ? config('services.door_list.signing_key') : null,
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->storeAliasesInPolymorphicColumns();
        $this->limitSignInAttempts();
        $this->limitSmsSignIn();
        $this->describeApiCallsAsTakingBearerTokens();
        $this->letRolesSeeTheirInsights();
        $this->letSupportVisitsOnlySee();
        $this->keepStaffToTheGymsPackage();
        $this->spellAmharicDatesInFull();
        $this->letUnusedSignInsExpire();
    }

    /**
     * A phone's sign-in unused for 30 days (staff app) or 90 (members app)
     * no longer works, so a lost phone doesn't stay signed in for ever
     * (ADR 0046). Each use moves its time on.
     */
    private function letUnusedSignInsExpire(): void
    {
        Sanctum::authenticateAccessTokensUsing(fn (PersonalAccessToken $token, bool $isValid): bool => $isValid && SignIns::isFresh($token));
    }

    /**
     * Carbon's Amharic cuts month names short (ኦክተ) and misspells some
     * (ጃንዩወሪ, ጡዋት); dates read with these instead, as the glossary sets
     * (docs/amharic-glossary.md, ADR 0041).
     */
    private function spellAmharicDatesInFull(): void
    {
        $months = ['ጃንዋሪ', 'ፌብሩዋሪ', 'ማርች', 'ኤፕሪል', 'ሜይ', 'ጁን', 'ጁላይ', 'ኦገስት', 'ሴፕቴምበር', 'ኦክቶበር', 'ኖቬምበር', 'ዲሴምበር'];
        $weekdays = ['እሁድ', 'ሰኞ', 'ማክሰኞ', 'ረቡዕ', 'ሐሙስ', 'ዓርብ', 'ቅዳሜ'];

        CarbonTranslator::get()->setMessages('am', [
            'months' => $months,
            'months_short' => $months,
            'weekdays' => $weekdays,
            'weekdays_short' => $weekdays,
            'weekdays_min' => $weekdays,
            'meridiem' => ['ጠዋት', 'ከሰዓት'],
            'ago' => ':time በፊት',
            'from_now' => ':time በኋላ',
            'before' => ':time በፊት',
            'after' => ':time በኋላ',
        ]);
    }

    /**
     * Each insight is seen by the roles it is for, at the gym the staff
     * member is acting at (ADR 0040).
     */
    private function letRolesSeeTheirInsights(): void
    {
        Gate::define('see-insight', function (User $user, Insight $insight): bool {
            $staff = app(CurrentStaff::class)->get();

            return $staff->user()->is($user) && $insight->isSeenBy($staff->role);
        });
    }

    /**
     * During a platform admin's support visit, every ability but seeing is
     * refused, whatever the policies would say (ADR 0048).
     */
    private function letSupportVisitsOnlySee(): void
    {
        Gate::before(function (mixed $user, string $ability): ?bool {
            if (! app(CurrentSupportVisit::class)->has()) {
                return null;
            }

            return in_array($ability, SupportAccess::ABILITIES_TO_SEE, true) ? null : false;
        });
    }

    /**
     * What a gym's platform plan doesn't include can be finished but not
     * started, in the staff panel and the staff API alike (ADR 0081).
     */
    private function keepStaffToTheGymsPackage(): void
    {
        Gate::before(fn (mixed $user, string $ability, array $arguments = []): ?Response => PackageAbilities::refusal($ability, $arguments));
    }

    /**
     * The API docs (/docs/api) say every call takes a Sanctum token as a bearer
     * token, so their "Authorize" box sends it, and name the gym in the path as
     * its slug. See ADR 0021.
     */
    private function describeApiCallsAsTakingBearerTokens(): void
    {
        Scramble::configure()
            ->withOperationTransformers(DocumentTheGymInThePath::class)
            ->withDocumentTransformers(function (OpenApi $openApi): void {
                $openApi->secure(SecurityScheme::http('bearer'));
            });
    }

    /**
     * Text messages go through the driver SMS_DRIVER names: "log" writes them to
     * the log, and "afromessage" sends them. See ADR 0010.
     */
    private function sendTextMessagesWithTheConfiguredDriver(): void
    {
        $this->app->bind(SmsSender::class, fn (): SmsSender => match (config('services.sms.driver')) {
            'log' => new LogSmsSender,
            'afromessage' => new AfroMessageSmsSender,
            default => throw new InvalidArgumentException('SMS_DRIVER must be "log" or "afromessage".'),
        });
    }

    /**
     * Pushes go through the driver PUSH_DRIVER names: "log" writes them to the
     * log, and "fcm" sends them through Firebase. See ADR 0012.
     */
    private function sendPushesWithTheConfiguredDriver(): void
    {
        $this->app->bind(PushSender::class, fn (): PushSender => match (config('services.push.driver')) {
            'log' => new LogPushSender,
            'fcm' => new FcmPushSender,
            default => throw new InvalidArgumentException('PUSH_DRIVER must be "log" or "fcm".'),
        });
    }

    /**
     * Polymorphic columns, such as personal_access_tokens.tokenable_type, store
     * these aliases instead of class names, so moving a class never breaks
     * stored rows. Every model used in a polymorphic relation must be listed.
     */
    private function storeAliasesInPolymorphicColumns(): void
    {
        Relation::enforceMorphMap([
            'user' => User::class,
            'member' => Member::class,
            'staff' => Staff::class,
            // What the money log is about (ADR 0046).
            'payment' => Payment::class,
            'payment_link' => PaymentLink::class,
            'membership' => Membership::class,
            'plan' => Plan::class,
            'promo_code' => PromoCode::class,
            'discount_group' => DiscountGroup::class,
            'referral_terms' => ReferralTerms::class,
            'agreement_limits' => AgreementLimits::class,
            'branch_rules' => BranchRules::class,
            'gym_rules' => GymRules::class,
            'hidden_feature' => HiddenFeature::class,
            'payment_agreement' => PaymentAgreement::class,
            'cash_count' => CashCount::class,
            'cash_handover' => CashHandover::class,
            'charge' => Charge::class,
            'invoice' => Invoice::class,
            'missed_fee' => MissedFee::class,
            'repeating_invoice' => RepeatingInvoice::class,
            'product' => Product::class,
            'stock_movement' => StockMovement::class,
            'shop_sale' => ShopSale::class,
            'branch' => Branch::class,
            'expense' => Expense::class,
            'repeating_expense' => RepeatingExpense::class,
            'training_package' => TrainingPackage::class,
            'training_pack' => TrainingPack::class,
            'class_pass_type' => ClassPassType::class,
            'class_pass' => ClassPass::class,
            'pay_settings' => PaySettings::class,
            'month_pay' => MonthPay::class,
            'salary_advance' => SalaryAdvance::class,
            'repeating_amount' => RepeatingAmount::class,
            'bank_file' => BankFile::class,
            'authority_payment' => AuthorityPayment::class,
        ]);
    }

    /**
     * Allow five sign-in attempts a minute for each phone number (or email
     * address) and IP.
     */
    private function limitSignInAttempts(): void
    {
        RateLimiter::for('login', function (Request $request): Limit {
            $signsInWith = $request->filled('phone')
                ? $this->phoneNumberIn($request)
                : Str::lower($request->string('email')->toString());

            return Limit::perMinute(5)->by($signsInWith.'|'.$request->ip());
        });
    }

    /**
     * Members' sign-in by SMS: a code a minute and five an hour for each phone
     * number, 20 codes an hour from each IP, and five tries a minute at signing
     * in. Each limit has its own key, so no two share a counter. See ADR 0010.
     */
    private function limitSmsSignIn(): void
    {
        RateLimiter::for('sms-codes', fn (Request $request): array => [
            Limit::perMinute(1)->by('minute:'.$this->phoneNumberIn($request)),
            Limit::perHour(5)->by('hour:'.$this->phoneNumberIn($request)),
            Limit::perHour(20)->by('ip:'.$request->ip()),
        ]);

        // Password links for staff who forgot theirs, counted the same way (ADR 0019).
        RateLimiter::for('password-links', fn (Request $request): array => [
            Limit::perMinute(1)->by('minute:'.$this->phoneNumberIn($request)),
            Limit::perHour(5)->by('hour:'.$this->phoneNumberIn($request)),
            Limit::perHour(20)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('sms-sign-in', fn (Request $request): Limit => Limit::perMinute(5)
            ->by($this->phoneNumberIn($request).'|'.$request->ip()));
    }

    /**
     * The request's phone number in E.164 form, so it counts the same however
     * it is typed, or as sent when it isn't a phone number.
     */
    private function phoneNumberIn(Request $request): string
    {
        $phone = $request->string('phone')->toString();

        try {
            return PhoneNumber::of($phone)->e164;
        } catch (InvalidPhoneNumber) {
            return $phone;
        }
    }
}
