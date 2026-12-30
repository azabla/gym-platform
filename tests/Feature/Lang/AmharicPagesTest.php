<?php

declare(strict_types=1);

use App\Domains\Announcements\Models\Announcement;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Identity\Models\User;
use App\Domains\Imports\Models\MemberImport;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Models\BankFile;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayAccount;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\RepeatingAmount;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\PlatformBilling\Models\GymInvoice;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Filament\Staff\Pages\BankFiles;
use App\Filament\Staff\Pages\MyEarnings;
use App\Filament\Staff\Pages\MyPay;
use App\Filament\Staff\Pages\PayAccounts;
use App\Filament\Staff\Pages\StaffPay;
use App\Filament\Staff\Pages\StaffPayMonth;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;

/*
| Renders every page of the staff panel for a staff member who reads
| Amharic, and fails on any word in Latin letters that isn't the gym's own
| data or one of the few names kept as they are (docs/amharic-glossary.md,
| ADR 0041).
*/

/** Words kept in Latin letters on purpose. */
const KEPT_IN_LATIN = ['CSV', 'QR', 'JPEG', 'PNG', 'WebP', 'Excel', 'Google', 'Sheets', 'NEWYEAR', 'BOLE', 'GYM', 'CJ12ABC34D', 'CHASECK_TEST', 'CHASECK', 'Settings', 'API', 'px', 'INV'];

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-24 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->staff = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $plan = Plan::factory()->for($this->gym)->create();
    $member = Member::factory()->for($this->branch, 'homeBranch')->create();
    $membership = Membership::factory()->for($member)->for($plan)->create(['starts_on' => '2026-11-01', 'ends_on' => '2026-11-30']);
    PaymentAgreement::factory()->about($membership)->withParts(['2026-11-01' => '100', '2026-12-30' => '200'])->create(['agreed_on' => '2026-11-01']);
    Payment::factory()->for($membership)->create(['paid_on' => '2026-11-01', 'branch_id' => $this->branch->id]);
    CheckIn::factory()->for($member)->for($this->branch)->create(['checked_in_at' => CarbonImmutable::parse('2026-11-23 06:30', 'UTC')]);
    Announcement::factory()->for($this->gym)->create(['title' => 'የበዓል ማስታወቂያ', 'body' => 'ሰኞ ሁለቱም ቅርንጫፎች ዝግ ናቸው።']);
    PromoCode::factory()->for($this->gym)->create();
    // A name also found inside a word kept in Latin letters, Excel.
    DiscountGroup::factory()->for($this->gym)->create(['name' => 'Ex']);
    BranchClosure::factory()->for($this->branch)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-01']);
    ChapaAccount::factory()->for($this->gym)->create();
    PaymentLink::factory()->for($membership)->create();
    // Staff clock in at the branch: one still in, one closed for them to check.
    ClockInScreen::setUp($this->branch, 'Tablet', $this->staff);
    ClockIn::factory()->create(['staff_id' => $this->staff->id, 'branch_id' => $this->branch->id, 'clocked_in_at' => CarbonImmutable::parse('2026-11-24 06:00', 'UTC'), 'clocked_out_at' => null]);
    ClockIn::factory()->create(['staff_id' => $this->staff->id, 'branch_id' => $this->branch->id, 'clocked_in_at' => CarbonImmutable::parse('2026-11-22 06:00', 'UTC'), 'closed_for_them_at' => CarbonImmutable::parse('2026-11-22 16:00', 'UTC')]);
    MemberImport::check($this->staff, 'members.csv', "full_name,phone,home_branch
ሀና ግርማ,0911223399,{$this->branch->name}
ዳዊት,12,{$this->branch->name}
", CarbonImmutable::parse('2026-11-24'));
    // An owner sees the platform's bill: its page, a banner while an invoice is due, and its message in their inbox, read in Amharic (ADR 0045).
    Filament::auth()->user()?->forceFill(['message_language' => 'am'])->save();
    GymSubscription::start($this->gym, new SubscriptionTerms(PlatformPlan::factory()->create()), firstBillingDay: CarbonImmutable::parse('2026-11-30'));
    GymInvoice::issueDue($this->gym);

    app()->setLocale('am');
    CarbonImmutable::setLocale('am');
});

afterEach(function () {
    app()->setLocale('en');
    CarbonImmutable::setLocale('en');
});

/**
 * The words in Latin letters a page shows, leaving out the gym's own data.
 *
 * @return list<string>
 */
function latinWordsShownIn(string $html): array
{
    $text = preg_replace('#<(script|style|template)\b.*?</\1>#si', ' ', $html) ?? '';
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
    // The English sample beside the English choice on My notifications, and the panel's and the sign-up page's addresses.
    $text = str_replace(['Members to call: 3 members to call…', '/staff/', url('join').'/'], ' ', $text);

    foreach (dataOfTheGym() as $value) {
        // A short one only as a whole word: a group named Ex would leave "cel" of Excel.
        $text = strlen($value) > 3
            ? str_replace($value, ' ', $text)
            : (string) preg_replace('/(?<![A-Za-z])'.preg_quote($value, '/').'(?![A-Za-z])/', ' ', $text);
    }

    preg_match_all('/\b[A-Za-z][A-Za-z_]+\b/', $text, $words);

    return array_values(array_unique(array_diff($words[0], KEPT_IN_LATIN)));
}

/**
 * Every string the test's records hold: names, codes, phones, notes.
 *
 * @return list<string>
 */
function dataOfTheGym(): array
{
    $values = [];

    foreach ([Organization::class, Branch::class, Plan::class, Member::class, Announcement::class, PromoCode::class, DiscountGroup::class, BranchClosure::class, Payment::class, PaymentLink::class, ChapaAccount::class, MemberImport::class, PlatformPlan::class, GymInvoice::class, ClockInScreen::class, User::class] as $model) {
        $records = method_exists($model, 'acrossOrganizations') ? $model::acrossOrganizations()->get() : $model::query()->get();

        foreach ($records as $record) {
            foreach ($record->getAttributes() as $value) {
                if (is_string($value) && strlen($value) > 1) {
                    $values[] = $value;
                }
            }
        }
    }

    usort($values, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

    return $values;
}

it('shows every resource page in Amharic', function () {
    $found = [];

    foreach (Filament::getPanel('staff')->getResources() as $resource) {
        /** @var class-string<Model> $model */
        $model = $resource::getModel();
        // The newest record: the first staff member is the owner signed in, who may not edit themselves.
        $record = $model::query()->latest((new $model)->getKeyName())->first();

        foreach ($resource::getPages() as $name => $registration) {
            $parameters = in_array($name, ['view', 'edit'], true) ? ['record' => $record?->getRouteKey()] : [];

            if ($parameters !== [] && $record === null) {
                continue;
            }

            $words = latinWordsShownIn(Livewire::test($registration->getPage(), $parameters)->html());

            if ($words !== []) {
                $found[class_basename($resource).'::'.$name] = $words;
            }
        }
    }

    expect($found)->toBe([]);
});

it('shows one person\'s pay for a month in Amharic', function () {
    PaySettings::of($this->gym)->set(true, true, 150);
    $month = CarbonImmutable::parse('2026-11-01');
    PayTerms::setFor($this->staff, PayBasis::Monthly, Money::of('20,000'), $month, true, true, $this->staff);
    Shift::factory()->create(['staff_id' => $this->staff->id, 'branch_id' => $this->branch->id, 'day' => '2026-11-23', 'starts_at' => '2026-11-23 05:00', 'ends_at' => '2026-11-23 13:00']);
    MonthPay::addLine($this->staff, $month, PayLineKind::Deduction, Money::of('9,000'), 'የጠፋ ቁልፍ', false, $this->staff);
    RepeatingAmount::start($this->staff, PayLineKind::Allowance, 'ትራንስፖርት', Money::of('1,000'), Money::of('600'), $month, null, $this->staff);
    RepeatingAmount::start($this->staff, PayLineKind::RepeatingDeduction, 'ቁጠባ', Money::of('100'), Money::zero(), $month, $month->addMonth(), $this->staff);

    $page = Livewire::withQueryParams(['person' => $this->staff->id, 'month' => '2026-11'])->test(StaffPayMonth::class);
    expect($page->html())->toContain('የገቢ ግብር')
        ->and(latinWordsShownIn($page->html()))->toBe([])
        ->and(latinWordsShownIn($page->mountAction('approvePay')->getMountedActionModalHtml()))->toBe([])
        ->and(latinWordsShownIn($page->unmountAction()->mountAction('setPay')->getMountedActionModalHtml()))->toBe([])
        ->and(latinWordsShownIn($page->unmountAction()->mountAction('giveAdvance')->getMountedActionModalHtml()))->toBe([]);

    foreach (['startRepeating', 'changeRepeating', 'stopRepeating'] as $action) {
        expect(latinWordsShownIn($page->unmountAction()->mountAction(TestAction::make($action)->schemaComponent('repeating'))->getMountedActionModalHtml()))->toBe([]);
    }

    $pay = MonthPay::approve($this->staff, $month, app(PaySheets::class)->for($this->staff, $month, CarbonImmutable::now())->net(), true, $this->staff);
    $payslip = (string) $this->get(MyPay::payslipOf($pay))->assertOk()->getContent();
    expect($payslip)->toContain('የገቢ ግብር')
        ->and(latinWordsShownIn($payslip))->toBe([])
        ->and(latinWordsShownIn(Livewire::test(StaffPay::class)->html()))->toBe([]);
});

it('shows the bank accounts staff are paid to in Amharic', function () {
    PayAccount::enter($this->staff, Bank::Awash, null, 'ሐና', '1111111111', $this->staff);
    $accountant = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Accountant, 'works_at_all_branches' => true]);
    PayAccount::enter($accountant, Bank::Dashen, null, 'ሐና', '2222222222', $accountant);

    $page = Livewire::test(PayAccounts::class);
    expect($page->html())->toContain('አዋሽ ባንክ')->and(latinWordsShownIn($page->html()))->toBe([]);

    foreach (['confirm', 'refuse', 'enterPayAccount'] as $action) {
        expect(latinWordsShownIn($page->mountTableAction($action, $accountant)->getMountedActionModalHtml()))->toBe([]);
        $page->unmountAction();
    }

    expect(latinWordsShownIn(Livewire::test(MyPay::class)->html()))->toBe([]);
});

it('shows the files to pay staff through a bank in Amharic', function () {
    $month = CarbonImmutable::parse('2026-11-01');
    PayTerms::setFor($this->staff, PayBasis::Monthly, Money::of('20,000'), $month, false, false, $this->staff);
    PayAccount::enter($this->staff, Bank::Awash, null, 'ሐና', '1111111111', $this->staff);
    MonthPay::approve($this->staff, $month, Money::of('20,000'), false, $this->staff);

    $page = Livewire::withQueryParams(['filters' => ['month' => ['value' => '2026-11']]])->test(StaffPay::class);
    expect(latinWordsShownIn($page->mountAction('makeBankFiles')->getMountedActionModalHtml()))->toBe([]);
    $file = BankFile::makeAll($this->gym, $month, $this->staff)[0];

    $files = Livewire::test(BankFiles::class);
    expect($files->html())->toContain('አዋሽ ባንክ')->and(latinWordsShownIn($files->html()))->toBe([]);

    foreach (['people', 'csv', 'markFilePaid', 'cancelFile'] as $action) {
        expect(latinWordsShownIn($files->mountTableAction($action, $file)->getMountedActionModalHtml()))->toBe([]);
        $files->unmountAction();
    }

    expect(latinWordsShownIn(Livewire::withQueryParams(['person' => $this->staff->id, 'month' => '2026-11'])->test(StaffPayMonth::class)->html()))->toBe([]);
});

it('shows every custom page and widget in Amharic', function () {
    $found = [];
    $panel = Filament::getPanel('staff');

    $forTrainers = [];

    foreach ([...$panel->getPages(), ...$panel->getWidgets()] as $component) {
        $class = is_string($component) ? $component : $component->widget;

        // Pages only trainers open, such as My earnings, are looked at as a trainer below.
        if (is_subclass_of($class, Page::class) && ! $class::canAccess()) {
            $forTrainers[] = $class;

            continue;
        }

        // One person's pay, which needs the person, has its own test above.
        if ($class === StaffPayMonth::class) {
            continue;
        }

        $words = latinWordsShownIn(Livewire::test($class)->html());

        if ($words !== []) {
            $found[class_basename($class)] = $words;
        }
    }

    actingAsStaffInPanel($this->gym, StaffRole::Trainer);

    foreach ($forTrainers as $class) {
        $words = latinWordsShownIn(Livewire::test($class)->html());

        if ($words !== []) {
            $found[class_basename($class)] = $words;
        }
    }

    expect($forTrainers)->toBe([MyEarnings::class])
        ->and($found)->toBe([]);
});
