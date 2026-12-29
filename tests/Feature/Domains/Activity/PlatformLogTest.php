<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\Models\PlatformActivity;
use App\Domains\Activity\PlatformLog;
use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Exceptions\GymSuspensionRefused;
use App\Domains\Organizations\Models\AnnouncedHoliday;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Models\SupportVisit;
use App\Domains\Organizations\Onboarding\NewGym;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Platform\PlatformAdmins;
use App\Domains\PlatformBilling\Enums\GymPaymentMethod;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\PlatformBilling\Models\GymInvoice;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlanRequest;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\EthiopianCalendar\PublicHoliday;
use App\Domains\Shared\Language\Language;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'Africa/Addis_Ababa'));
    $this->admin = User::factory()->create(['name' => 'Selam Tadesse']);
    $this->admin->makePlatformAdmin();
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->plan = PlatformPlan::factory()->create(['name' => 'Standard']);

    // The lines written by what was just done.
    $this->lines = fn (): array => PlatformActivity::query()->orderBy('id')->get()
        ->map(fn (PlatformActivity $line): array => [$line->action, $line->user_id, $line->organization_id, $line->details])->all();
});

it('writes one line for each thing done to a gym, with who, which gym and what changed', function () {
    $gym = $this->gym;
    $gym->changeDetails('Demo Gym Bole', 'Africa/Addis_Ababa', Language::Amharic, $this->admin);
    $gym->suspend($this->admin, ' Owner asked. ');
    $gym->resume($this->admin, 'Back.');
    $gym->close($this->admin, 'Sold.');
    $gym->refresh()->reopen($this->admin);
    SupportVisit::start($this->admin, $gym, 'Owner called.');
    SupportVisit::start($this->admin, $gym, 'The same visit.');

    expect(($this->lines)())->toEqual([
        [PlatformAction::GymEdited, $this->admin->id, $gym->id, ['name' => 'Demo Gym Bole', 'name_was' => 'Demo Gym', 'message_language' => 'am', 'message_language_was' => 'en']],
        [PlatformAction::GymPaused, $this->admin->id, $gym->id, ['reason' => 'Owner asked.']],
        [PlatformAction::GymResumed, $this->admin->id, $gym->id, ['note' => 'Back.']],
        [PlatformAction::GymClosed, $this->admin->id, $gym->id, ['reason' => 'Sold.']],
        [PlatformAction::GymReopened, $this->admin->id, $gym->id, ['note' => null]],
        [PlatformAction::SupportVisitStarted, $this->admin->id, $gym->id, ['reason' => 'Owner called.']],
    ]);
});

it('writes one line for each thing done with a gym\'s billing', function () {
    $subscription = GymSubscription::start($this->gym, new SubscriptionTerms($this->plan), trialDays: 10, admin: $this->admin);
    $subscription->extendTrial($this->gym, CarbonImmutable::parse('2027-01-10'), $this->admin);
    $subscription->change(new SubscriptionTerms($this->plan, monthlyPriceOverride: Money::of('1,800')), $this->admin);
    $this->travelTo(CarbonImmutable::parse('2027-01-11 10:00', 'Africa/Addis_Ababa'));
    $first = GymInvoice::issueNext($this->gym);
    $first->void($this->admin, 'Wrong price.');
    $second = GymInvoice::issueNext($this->gym);
    $second->moveGraceTo(CarbonImmutable::parse('2027-02-01'), $this->admin);
    $second->recordPayment(Money::of('1,800'), GymPaymentMethod::Telebirr, 'tb 123', CarbonImmutable::parse('2027-01-11'), $this->admin);

    $lines = ($this->lines)();

    expect(array_column($lines, 0))->toBe([
        PlatformAction::BillingSetUp, PlatformAction::TrialExtended, PlatformAction::BillingChanged,
        PlatformAction::InvoiceVoided, PlatformAction::InvoiceGivenTime, PlatformAction::InvoicePaymentRecorded,
    ])
        ->and($lines[0][3])->toMatchArray(['plan' => 'Standard', 'monthly_price' => '2,000.00 ETB', 'trial_ends_on' => '2027-01-07'])
        ->and($lines[1][3])->toEqual(['until' => '2027-01-10', 'until_was' => '2027-01-07'])
        ->and($lines[2][3])->toEqual(['plan' => 'Standard', 'monthly_price' => '1,800.00 ETB', 'monthly_price_was' => '2,000.00 ETB'])
        ->and($lines[3][3])->toEqual(['invoice' => $first->reference(), 'total' => $first->total->format(), 'reason' => 'Wrong price.'])
        ->and($lines[5][3])->toEqual(['invoice' => $second->reference(), 'amount' => '1,800.00 ETB', 'method' => 'Telebirr', 'reference' => 'TB123', 'paid_on' => '2027-01-11'])
        ->and(array_unique(array_column($lines, 2)))->toBe([$this->gym->id]);
});

it('writes one line for a request accepted or declined, not another for the plan it changes', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->plan));
    $premium = PlatformPlan::factory()->create(['name' => 'Premium']);
    PlanRequest::ask($this->owner, $premium)->decline($this->admin, 'Pay first.');
    PlanRequest::ask($this->owner, $premium)->accept(new SubscriptionTerms($premium), $this->admin);

    $lines = array_slice(($this->lines)(), 1);

    expect($lines)->toHaveCount(2)
        ->and($lines[0][0])->toBe(PlatformAction::PlanRequestDeclined)
        ->and($lines[0][3])->toEqual(['plan' => 'Premium', 'reason' => 'Pay first.'])
        ->and($lines[1][0])->toBe(PlatformAction::PlanRequestAccepted)
        ->and($lines[1][3])->toMatchArray(['plan' => 'Premium', 'plan_was' => 'Standard']);
});

it('writes one line for each change to a plan and to a holiday', function () {
    $plan = PlatformPlan::add(['name' => 'Small', 'monthly_price' => Money::of('900'), 'extra_branch_price' => Money::of('0')], [Feature::Classes], [], $this->admin);
    $plan->change(['name' => 'Small', 'monthly_price' => Money::of('950')], [Feature::Classes, Feature::Leads], ['members' => 100], $this->admin);
    $plan->retire($this->admin);
    $plan->offerAgain($this->admin);
    $day = AnnouncedHoliday::announce(PublicHoliday::Mawlid, CarbonImmutable::parse('2031-07-02'), $this->admin);
    $day->correct(PublicHoliday::Mawlid, CarbonImmutable::parse('2031-07-03'), $this->admin);
    $day->remove($this->admin);

    $lines = ($this->lines)();

    expect(array_column($lines, 0))->toBe([
        PlatformAction::PlanAdded, PlatformAction::PlanEdited, PlatformAction::PlanRetired, PlatformAction::PlanOfferedAgain,
        PlatformAction::HolidayAdded, PlatformAction::HolidayCorrected, PlatformAction::HolidayRemoved,
    ])
        ->and($lines[1][3])->toEqual(['plan' => 'Small', 'monthly_price' => '950.00 ETB', 'monthly_price_was' => '900.00 ETB', 'most_members' => 100, 'most_members_was' => null, 'added' => Feature::Leads->label()])
        ->and($lines[5][3])->toEqual(['holiday' => 'mawlid', 'date' => '2031-07-03', 'date_was' => '2031-07-02']);
});

it('writes one line for each change to the admins', function () {
    $abel = PlatformAdmins::add(PhoneNumber::of('0911 22 33 44'), 'Abel', PlatformRole::Support, $this->admin);
    PlatformAdmins::changeRole($abel, PlatformRole::Full, $this->admin);
    PlatformAdmins::resetAuthenticator($abel, $this->admin);
    PlatformAdmins::remove($abel, $this->admin);

    expect(array_map(fn (array $line): array => [$line[0], $line[3]], ($this->lines)()))->toEqual([
        [PlatformAction::AdminAdded, ['name' => 'Abel', 'role' => 'support']],
        [PlatformAction::AdminRoleChanged, ['name' => 'Abel', 'role' => 'full', 'role_was' => 'support']],
        [PlatformAction::AdminAuthenticatorReset, ['name' => 'Abel']],
        [PlatformAction::AdminRemoved, ['name' => 'Abel']],
    ]);
});

it('says nobody did it when a gym or an admin is made with a command on the server', function () {
    $this->artisan('platform:admins', ['action' => 'add', '--phone' => '0911223344', '--name' => 'Abel', '--role' => 'support'])->assertSuccessful();
    $owner = Organization::open(new NewGym('Bole Fitness', 'bole-fitness', 'Africa/Addis_Ababa', Language::English, 'Main', 'Meron', PhoneNumber::of('0911 55 66 77')));

    expect(($this->lines)())->toEqual([
        [PlatformAction::AdminAdded, null, null, ['name' => 'Abel', 'role' => 'support']],
        [PlatformAction::GymOpened, null, $owner->organization_id, ['name' => 'Bole Fitness', 'slug' => 'bole-fitness']],
    ]);
});

it('leaves no line when something is refused, fails or changes nothing', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->plan));
    $before = PlatformActivity::query()->count();

    expect(fn () => $this->gym->resume($this->admin))->toThrow(GymSuspensionRefused::class)
        ->and(fn () => GymSubscription::of($this->gym)->extendTrial($this->gym, CarbonImmutable::parse('2027-05-01'), $this->admin))->toThrow(BillingRefused::class)
        ->and(fn () => DB::transaction(function (): void {
            $this->gym->suspend($this->admin, 'Half done.');

            throw new RuntimeException('It failed.');
        }))->toThrow(RuntimeException::class);

    $this->gym->refresh()->changeDetails($this->gym->name, $this->gym->timezone, $this->gym->messageLanguage(), $this->admin);
    GymSubscription::of($this->gym)->change(new SubscriptionTerms($this->plan), $this->admin);

    expect(PlatformActivity::query()->count())->toBe($before);
});

it('never lets a line be changed or deleted, not even in the database', function (string $sql) {
    $line = PlatformLog::record(PlatformAction::GymPaused, $this->admin, $this->gym, ['reason' => 'Unpaid.']);

    expect(fn () => $line->forceFill(['user_id' => null])->save())->toThrow(LogicException::class)
        ->and(fn () => $line->delete())->toThrow(LogicException::class)
        ->and(fn () => DB::transaction(fn () => DB::statement($sql)))->toThrow(QueryException::class);
})->with(['UPDATE platform_activity SET user_id = NULL', 'DELETE FROM platform_activity']);
