<?php

namespace App\Reports;

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\StaffPayExpense;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Shared\Dates\ReadableDate;
use Carbon\CarbonImmutable;
use Closure;

/**
 * A money log record as a line in the reader's language (ADR 0046), for the
 * panel, the CSV report and the staff API alike (ADR 0069). Records keep
 * what they showed when written: amounts as written, dates as "2026-11-28".
 */
final class MoneyLogText
{
    /**
     * Each rule changed, what it was and what it is now (ADR 0082).
     *
     * @param  array<string, mixed>  $details
     * @param  string|null  $whenNull  what no number reads as, for a branch
     */
    private static function rulesSet(array $details, ?string $whenNull = null): string
    {
        $changes = [];
        $inWords = fn (GymRule $rule, mixed $value): string => $value === null && $whenNull !== null ? $whenNull : $rule->inWords($value);

        foreach (GymRule::cases() as $rule) {
            if (array_key_exists($rule->value, $details)) {
                $changes[] = __(':setting: :to (was :from)', [
                    'setting' => __($rule->label()),
                    'to' => $inWords($rule, $details[$rule->value]),
                    'from' => $inWords($rule, $details[$rule->value.'_was'] ?? null),
                ]);
            }
        }

        return implode(' · ', $changes);
    }

    public static function of(ActivityRecord $record): string
    {
        $details = $record->detailsWithMember();
        $text = fn (string $key): string => isset($details[$key]) ? (string) $details[$key] : '';
        $date = fn (string $key): string => $text($key) === '' ? '' : ReadableDate::short(CarbonImmutable::parse($text($key)), app()->getLocale());
        $staffPay = fn (): string => __(StaffPayExpense::tryFrom($text('kind'))?->label() ?? '');
        $month = fn (): string => ReadableDate::month(CarbonImmutable::parse($text('month')), app()->getLocale());
        $aMonth = fn (string $key): string => ReadableDate::month(CarbonImmutable::parse($text($key)), app()->getLocale());
        $way = fn (): string => $text('kind') === PayLineKind::Allowance->value ? __('added') : __('taken off');
        $untaxed = fn (): string => $text('untaxed') === '' ? '' : ' '.__('(:amount of it untaxed)', ['amount' => $text('untaxed')]);
        $instead = fn (): string => $text('was_last_four') === '' ? '' : ' '.__('(instead of the one ending :last_four)', ['last_four' => $text('was_last_four')]);
        $method = fn (): string => self::methodName($text('method'));
        $repeats = fn (): string => $text('frequency') === 'weekly'
            ? __('every :weekday', ['weekday' => ReadableDate::weekday((int) $text('day'), app()->getLocale())])
            : __('every month on day :day', ['day' => $text('day')]);

        $line = match ($record->action) {
            ActivityAction::PaymentReceived => __('Receipt :receipt: :amount by :method, paid on :paid_on', ['receipt' => $text('receipt'), 'amount' => $text('amount'), 'method' => $method(), 'paid_on' => $date('paid_on')]),
            ActivityAction::PaymentRefunded => __('Refund, receipt :receipt: :amount by :method', ['receipt' => $text('receipt'), 'amount' => $text('amount'), 'method' => $method()]),
            ActivityAction::PaymentVoided => __('Receipt :receipt of :amount voided: :reason', ['receipt' => $text('receipt'), 'amount' => $text('amount'), 'reason' => $text('reason')]),
            ActivityAction::MembershipSold => __(':plan from :starts_on at :price', ['plan' => $text('plan'), 'starts_on' => $date('starts_on'), 'price' => $text('price')])
                .(($details['discounted'] ?? false) === true ? ' '.__('(plan price :plan_price; :reason)', ['plan_price' => $text('plan_price'), 'reason' => $text('discount_reason') === '' ? __('no reason given') : $text('discount_reason')]) : ''),
            ActivityAction::MembershipCancelled => __(':plan at :price cancelled: :reason', ['plan' => $text('plan'), 'price' => $text('price'), 'reason' => $text('reason')]),
            ActivityAction::MembershipChanged => __(':from changed to :to at :price, until :ends_on', ['from' => $text('from'), 'to' => $text('to'), 'price' => $text('price'), 'ends_on' => $date('ends_on')])
                .' · '.__(':unused unused, :credit moved to the new plan', ['unused' => $text('unused'), 'credit' => $text('credit')])
                .($text('left_to_refund') === '' ? '' : ' · '.__(':amount left to refund', ['amount' => $text('left_to_refund')]))
                .($text('still_owed') === '' ? '' : ' · '.__(':amount still owed on the old plan', ['amount' => $text('still_owed')])),
            ActivityAction::MembershipFrozen => trans_choice('Frozen :count day from :starts_on: :reason|Frozen :count days from :starts_on: :reason', (int) $text('days'), ['starts_on' => $date('starts_on'), 'reason' => $text('reason')]),
            ActivityAction::MembershipExtendedForPause => trans_choice('Extended by :count day because the gym was paused from :from to :until|Extended by :count days because the gym was paused from :from to :until', (int) $text('days'), ['from' => $date('paused_from'), 'until' => $date('paused_until')]),
            ActivityAction::MemberDataCopied => ($details['by_member'] ?? false) === true
                ? __('The member downloaded a copy of their data in the app')
                : __('A copy of the member\'s data was downloaded'),
            ActivityAction::DiscountGiven => __('Put in the :group discount group (:discount)', ['group' => $text('group'), 'discount' => $text('discount')]),
            ActivityAction::DiscountRemoved => __('Taken out of the :group discount group', ['group' => $text('group')]),
            ActivityAction::PaymentLinkCancelled => __('Payment link for :amount cancelled', ['amount' => $text('amount')]),
            ActivityAction::PaymentLinkRefunded => __('Payment link of :amount refunded from Chapa', ['amount' => $text('amount')]),
            ActivityAction::PlanPriced => ($details['created'] ?? false) === true
                ? __(':plan added at :to', ['plan' => $text('plan'), 'to' => $text('to')])
                : __(':plan price changed from :from to :to', ['plan' => $text('plan'), 'from' => $text('from'), 'to' => $text('to')]),
            ActivityAction::TrainingPackagePriced => ($details['created'] ?? false) === true
                ? __(':package added at :to', ['package' => $text('package'), 'to' => $text('to')])
                : __(':package price changed from :from to :to', ['package' => $text('package'), 'from' => $text('from'), 'to' => $text('to')]),
            ActivityAction::TrainingPackSold => __(':package with :trainer, :sessions sessions at :price, from :starts_on to :ends_on', ['package' => $text('package'), 'trainer' => $text('trainer'), 'sessions' => $text('sessions'), 'price' => $text('price'), 'starts_on' => $date('starts_on'), 'ends_on' => $date('ends_on')])
                .self::discountOf($details, $text),
            ActivityAction::TrainingPackCancelled => __(':package at :price cancelled: :reason', ['package' => $text('package'), 'price' => $text('price'), 'reason' => $text('reason')]),
            ActivityAction::ClassPassTypePriced => ($details['created'] ?? false) === true
                ? __(':pass added at :to', ['pass' => $text('pass'), 'to' => $text('to')])
                : __(':pass price changed from :from to :to', ['pass' => $text('pass'), 'from' => $text('from'), 'to' => $text('to')]),
            ActivityAction::ClassPassSold => __(':pass, :classes classes at :price, from :starts_on to :ends_on', ['pass' => $text('pass'), 'classes' => $text('classes'), 'price' => $text('price'), 'starts_on' => $date('starts_on'), 'ends_on' => $date('ends_on')])
                .(($details['in_app'] ?? false) === true ? ' · '.__('in the app') : '')
                .self::discountOf($details, $text),
            ActivityAction::ClassPassCancelled => __(':pass at :price cancelled: :reason', ['pass' => $text('pass'), 'price' => $text('price'), 'reason' => $text('reason')]),
            ActivityAction::TrainerRateSet => $text('was') === ''
                ? __(':trainer paid :rate a session', ['trainer' => $text('trainer'), 'rate' => $text('rate')])
                : __(':trainer\'s pay changed from :was to :rate a session', ['trainer' => $text('trainer'), 'was' => $text('was'), 'rate' => $text('rate')]),
            ActivityAction::PromoCodeSaved => self::changed($details, __('Promo code :code', ['code' => $text('code')]), $text('discount'), $text('was_discount')),
            ActivityAction::DiscountGroupSaved => self::changed($details, __('Discount group :group', ['group' => $text('group')]), $text('discount'), $text('was_discount')),
            ActivityAction::ReferralTermsSet => __('Refer a friend: the member gets :reward, the friend :welcome', ['reward' => $text('reward') === '' ? __('nothing') : $text('reward'), 'welcome' => $text('welcome') === '' ? __('nothing') : $text('welcome')]),
            ActivityAction::AgreementLimitsSet => (int) $text('most_parts') === 0
                ? __('Paying in parts: only owners and managers agree parts')
                : trans_choice('{1} Paying in parts: receptionists agree 1 part at most, within :days days|[2,*] Paying in parts: receptionists agree :count parts at most, within :days days', (int) $text('most_parts'), ['days' => $text('most_days')]),
            ActivityAction::BranchRulesSet => $text('branch').': '.self::rulesSet($details, __('the gym\'s')),
            ActivityAction::GymRulesSet => self::rulesSet($details),
            ActivityAction::FeatureHidden => __(':feature switched off for the gym', ['feature' => __(Feature::tryFrom($text('feature'))?->label() ?? '')]),
            ActivityAction::FeatureShown => __(':feature switched on again for the gym', ['feature' => __(Feature::tryFrom($text('feature'))?->label() ?? '')]),
            ActivityAction::PartsAgreed => trans_choice('{1} :member pays :total owed on :for in 1 part, on :last_on|[2,*] :member pays :total owed on :for in :count parts, the last on :last_on', (int) $text('parts'), ['member' => $text('member'), 'total' => $text('total'), 'for' => $text('for'), 'last_on' => $date('last_on')])
                .(($details['replaced'] ?? false) === true ? ' · '.__('agreed again') : '')
                .(($details['past_the_limits'] ?? false) === true ? ' · '.__('past the desk\'s limits') : ''),
            ActivityAction::AgreementEnded => __('Parts agreed with :member for :for ended: :reason', ['member' => $text('member'), 'for' => $text('for'), 'reason' => $text('reason')]),
            ActivityAction::CashCounted => __('Counted :counted, should have had :expected', ['counted' => $text('counted'), 'expected' => $text('expected')])
                .($text('note') === '' ? '' : ': '.$text('note')),
            ActivityAction::CashFloatSet => $text('was_float') === ''
                ? __('Opening float at :branch set to :float', ['branch' => $text('branch'), 'float' => $text('float')])
                : __('Opening float at :branch changed from :was to :float', ['branch' => $text('branch'), 'was' => $text('was_float'), 'float' => $text('float')]),
            ActivityAction::ChargePriced => ($details['created'] ?? false) === true
                ? __(':charge added at :to', ['charge' => $text('charge'), 'to' => $text('to')])
                : __(':charge price changed from :from to :to', ['charge' => $text('charge'), 'from' => $text('from'), 'to' => $text('to')]),
            ActivityAction::ProductPriced => (($details['created'] ?? false) === true
                ? __(':product added at :to', ['product' => $text('product'), 'to' => $text('to')])
                : ($text('from') === $text('to')
                    ? __(':product price stays :to', ['product' => $text('product'), 'to' => $text('to')])
                    : __(':product price changed from :from to :to', ['product' => $text('product'), 'from' => $text('from'), 'to' => $text('to')])))
                .($text('cost') === '' ? '' : ' · '.__('costs :cost', ['cost' => $text('cost')])),
            ActivityAction::StockCounted => __('Counted :counted :product at :branch, should have had :expected', ['counted' => $text('counted'), 'product' => $text('product'), 'branch' => $text('branch'), 'expected' => $text('expected')])
                .($text('note') === '' ? '' : ': '.$text('note')),
            ActivityAction::ShopSaleRecorded => $text('member') === ''
                ? trans_choice('{1} Sale :sale of :total to a walk-in, 1 item|[2,*] Sale :sale of :total to a walk-in, :count items', (int) $text('items'), ['sale' => $text('sale'), 'total' => $text('total')])
                : trans_choice('{1} Sale :sale of :total to :member, 1 item|[2,*] Sale :sale of :total to :member, :count items', (int) $text('items'), ['sale' => $text('sale'), 'total' => $text('total'), 'member' => $text('member')])
                    .($text('invoice') === '' ? '' : ', '.__('to pay later on :invoice', ['invoice' => $text('invoice')])),
            ActivityAction::ShopSaleVoided => __('Sale :sale of :total voided: :reason', ['sale' => $text('sale'), 'total' => $text('total'), 'reason' => $text('reason')]),
            ActivityAction::MissedFeeLeftOff => __(':fee not charged to :member (:for)', ['fee' => $text('fee'), 'member' => $text('member'), 'for' => $text('for')]),
            ActivityAction::InvoiceRaised => trans_choice('{1} Invoice :invoice of :total to :member, 1 line|[2,*] Invoice :invoice of :total to :member, :count lines', (int) $text('lines'), ['invoice' => $text('invoice'), 'total' => $text('total'), 'member' => $text('member')]),
            ActivityAction::RepeatingInvoiceStarted => __('Repeating invoice of :total to :member, :repeats', ['total' => $text('total'), 'member' => $text('member'), 'repeats' => $repeats()]),
            ActivityAction::RepeatingInvoiceChanged => __('Repeating invoice to :member changed: :total, :repeats', ['total' => $text('total'), 'member' => $text('member'), 'repeats' => $repeats()]),
            ActivityAction::RepeatingInvoiceStopped => $text('reason') === ''
                ? __('Repeating invoice of :total to :member stopped', ['total' => $text('total'), 'member' => $text('member')])
                : __('Repeating invoice of :total to :member stopped: :reason', ['total' => $text('total'), 'member' => $text('member'), 'reason' => $text('reason')]),
            ActivityAction::InvoiceCancelled => __('Invoice :invoice of :total cancelled: :reason', ['invoice' => $text('invoice'), 'total' => $text('total'), 'reason' => $text('reason')]),
            ActivityAction::CashHandedOver => __(':from handed :amount to :to', ['from' => $text('from'), 'amount' => $text('amount'), 'to' => $text('to')])
                .($text('note') === '' ? '' : ': '.$text('note')),
            ActivityAction::CashBanked => __(':from banked :amount, reference :reference', ['from' => $text('from'), 'amount' => $text('amount'), 'reference' => $text('reference')]),
            ActivityAction::CashHandoverConfirmed => __(':to confirmed getting :amount from :from', ['to' => $text('to'), 'amount' => $text('amount'), 'from' => $text('from')]),
            ActivityAction::CashHandoverCancelled => __('Handover of :amount from :from cancelled: :reason', ['amount' => $text('amount'), 'from' => $text('from'), 'reason' => $text('reason')]),
            ActivityAction::CashHandoverUnconfirmed => __(':to hasn\'t confirmed getting :amount from :from for a day', ['to' => $text('to'), 'amount' => $text('amount'), 'from' => $text('from')]),
            ActivityAction::CashCountChecked => __('Checked a count of :counted', ['counted' => $text('counted')])
                .($text('note') === '' ? '' : ': '.$text('note')),
            ActivityAction::ExpenseRecorded => __(':category: :amount by :method, paid on :paid_on', ['category' => $text('category'), 'amount' => $text('amount'), 'method' => $method(), 'paid_on' => $date('paid_on')])
                .($text('payee') === '' ? '' : ' · '.$text('payee')),
            ActivityAction::ExpenseVoided => __(':category expense of :amount voided: :reason', ['category' => $text('category'), 'amount' => $text('amount'), 'reason' => $text('reason')]),
            ActivityAction::RepeatingExpenseStarted => __(':category: :amount every month on day :day, from :starts_on', ['category' => $text('category'), 'amount' => $text('amount'), 'day' => $text('day'), 'starts_on' => $date('starts_on')]),
            ActivityAction::RepeatingExpenseChanged => __(':category every month changed from :from to :to', ['category' => $text('category'), 'from' => $text('from'), 'to' => $text('to')]),
            ActivityAction::RepeatingExpenseStopped => __(':category of :amount every month stopped', ['category' => $text('category'), 'amount' => $text('amount')]),
            ActivityAction::PayTermsSet => $text('was_basis') === ''
                ? __(':person\'s pay from :starts_on: :pay', ['person' => $text('person'), 'pay' => self::pay($text('basis'), $text('amount')), 'starts_on' => $date('starts_on')])
                : __(':person\'s pay from :starts_on: :pay, was :was', ['person' => $text('person'), 'was' => self::pay($text('was_basis'), $text('was_amount')), 'pay' => self::pay($text('basis'), $text('amount')), 'starts_on' => $date('starts_on')]),
            ActivityAction::PaySettingsSet => __('Income tax: :tax. Pension: :pension. Extra hours at :percent%', [
                'tax' => ($details['takes_tax'] ?? false) === true ? __('taken') : __('not taken'),
                'pension' => ($details['takes_pension'] ?? false) === true ? __('taken') : __('not taken'),
                'percent' => $text('extra_hours_percent'),
            ]),
            ActivityAction::PayApproved => __(':person\'s pay for :month approved: :net', ['person' => $text('person'), 'month' => $month(), 'net' => $text('net')])
                .(str_starts_with($text('taken_off'), '0.00') ? '' : ' '.__('(:earned less :taken_off)', ['earned' => $text('earned'), 'taken_off' => $text('taken_off')])),
            ActivityAction::PaySentBack => __(':person\'s pay of :net for :month sent back: :reason', ['person' => $text('person'), 'month' => $month(), 'net' => $text('net'), 'reason' => $text('reason')]),
            ActivityAction::PayPaid => __(':person\'s pay for :month: :net by :method, paid on :paid_on', ['person' => $text('person'), 'month' => $month(), 'net' => $text('net'), 'method' => $method(), 'paid_on' => $date('paid_on')]),
            ActivityAction::PayPaymentUndone => __(':person\'s pay of :net for :month no longer marked paid: :reason', ['person' => $text('person'), 'month' => $month(), 'net' => $text('net'), 'reason' => $text('reason')]),
            ActivityAction::AdvanceGiven => trans_choice('{1} Advance of :amount to :person by :method, taken back in 1 month|[2,*] Advance of :amount to :person by :method, taken back over :count months', (int) $text('months'), ['amount' => $text('amount'), 'person' => $text('person'), 'method' => $method()]),
            ActivityAction::AdvanceCancelled => __('Advance of :amount to :person cancelled: :reason', ['amount' => $text('amount'), 'person' => $text('person'), 'reason' => $text('reason')]),
            ActivityAction::PayTaxPaid => __(':what for :month paid over: :amount by :method, on :paid_on', ['what' => $staffPay(), 'month' => $month(), 'amount' => $text('amount'), 'method' => $method(), 'paid_on' => $date('paid_on')]),
            ActivityAction::PayTaxUndone => __(':what of :amount for :month no longer recorded as paid over: :reason', ['what' => $staffPay(), 'amount' => $text('amount'), 'month' => $month(), 'reason' => $text('reason')]),
            ActivityAction::RepeatingAmountStarted => __(':person: :name, :amount :way every month from :month', ['person' => $text('person'), 'name' => $text('name'), 'amount' => $text('amount'), 'way' => $way(), 'month' => $aMonth('first_month')])
                .($text('last_month') === '' ? '' : ' '.__('until :month', ['month' => $aMonth('last_month')]))
                .$untaxed(),
            ActivityAction::RepeatingAmountChanged => __(':person: :name from :month: :amount every month, was :was', ['person' => $text('person'), 'name' => $text('name'), 'month' => $aMonth('first_month'), 'amount' => $text('amount'), 'was' => $text('was')])
                .$untaxed(),
            ActivityAction::RepeatingAmountStopped => match (true) {
                ($details['taken_away'] ?? false) === true => __(':person: :name of :amount every month taken away', ['person' => $text('person'), 'name' => $text('name'), 'amount' => $text('amount')]),
                $text('last_month') === '' => __(':person: :name of :amount carries on every month', ['person' => $text('person'), 'name' => $text('name'), 'amount' => $text('amount')]),
                default => __(':person: :name of :amount stops after :month', ['person' => $text('person'), 'name' => $text('name'), 'amount' => $text('amount'), 'month' => $aMonth('last_month')]),
            },
            ActivityAction::PayAccountEntered => __(($details['in_use'] ?? false) === true
                ? ':person is paid to :bank, account ending :last_four'
                : ':person\'s account at :bank ending :last_four waits to be confirmed', ['person' => $text('person'), 'bank' => self::bank($text('bank')), 'last_four' => $text('last_four')]).$instead(),
            ActivityAction::PayAccountConfirmed => __(':person\'s account at :bank ending :last_four confirmed', ['person' => $text('person'), 'bank' => self::bank($text('bank')), 'last_four' => $text('last_four')]).$instead(),
            ActivityAction::PayAccountRefused => __(':person\'s account at :bank ending :last_four refused: :reason', ['person' => $text('person'), 'bank' => self::bank($text('bank')), 'last_four' => $text('last_four'), 'reason' => $text('reason')]),
            ActivityAction::PayAccountRemoved => __(':person\'s account at :bank ending :last_four removed', ['person' => $text('person'), 'bank' => self::bank($text('bank')), 'last_four' => $text('last_four')]),
            ActivityAction::BankFileMade => trans_choice('{1} File for :bank with the pay of 1 person for :month: :total|[2,*] File for :bank with the pay of :count people for :month: :total', (int) $text('people'), ['bank' => self::bank($text('bank')), 'month' => $month(), 'total' => $text('total')]),
            ActivityAction::BankFileDownloaded => __('File for :bank with pay for :month downloaded: :total', ['bank' => self::bank($text('bank')), 'month' => $month(), 'total' => $text('total')]),
            ActivityAction::BankFilePaid => trans_choice('{1} File for :bank with pay for :month marked paid, 1 person: :total|[2,*] File for :bank with pay for :month marked paid, :count people: :total', (int) $text('people'), ['bank' => self::bank($text('bank')), 'month' => $month(), 'total' => $text('total')])
                .((int) $text('failed') > 0 ? ' · '.trans_choice('{1} 1 transfer failed|[2,*] :count transfers failed', (int) $text('failed')) : ''),
            ActivityAction::BankFileCancelled => __('File for :bank with pay for :month cancelled: :total', ['bank' => self::bank($text('bank')), 'month' => $month(), 'total' => $text('total')]),
        };

        return ($details['backdated'] ?? false) === true ? $line.' · '.__('backdated') : $line;
    }

    /**
     * " (list price 6,000.00 ETB; Promo code PT25)" after a sale below its
     * list price (ADR 0058), or nothing.
     *
     * @param  array<string, scalar|null>  $details
     * @param  Closure(string): string  $text
     */
    private static function discountOf(array $details, Closure $text): string
    {
        if (($details['discounted'] ?? false) !== true) {
            return '';
        }

        return ' '.__('(list price :list_price; :reason)', ['list_price' => $text('list_price'), 'reason' => $text('discount_reason') === '' ? __('no reason given') : $text('discount_reason')]);
    }

    /**
     * "Promo code NEWYEAR added: 10%", or "… changed from 10% to 25%".
     *
     * @param  array<string, scalar|null>  $details
     */
    private static function changed(array $details, string $what, string $discount, string $was): string
    {
        return match (true) {
            ($details['created'] ?? false) === true => __(':what added: :discount', ['what' => $what, 'discount' => $discount]),
            $was !== '' => __(':what changed from :was to :discount', ['what' => $what, 'was' => $was, 'discount' => $discount]),
            default => __(':what changed: :discount', ['what' => $what, 'discount' => $discount]),
        };
    }

    /**
     * "12,000.00 ETB a month", what someone is paid (ADR 0080).
     */
    private static function pay(string $basis, string $amount): string
    {
        return match (PayBasis::tryFrom($basis)) {
            PayBasis::Monthly => __(':amount a month', ['amount' => $amount]),
            PayBasis::Hourly => __(':amount an hour', ['amount' => $amount]),
            PayBasis::Sessions => __('for sessions only'),
            PayBasis::None, null => __('not paid here'),
        };
    }

    /**
     * A bank's name in the reader's language, or as it was typed.
     */
    private static function bank(string $bank): string
    {
        $known = Bank::tryFrom($bank);

        return $known === null ? $bank : __($known->label());
    }

    private static function methodName(string $method): string
    {
        $paymentMethod = PaymentMethod::tryFrom($method);

        return $paymentMethod === null ? '' : __($paymentMethod->label());
    }
}
