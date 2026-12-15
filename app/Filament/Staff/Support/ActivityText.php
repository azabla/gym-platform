<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Filament\Staff\Resources\Branches\BranchResource;
use App\Filament\Staff\Resources\CashCounts\CashCountResource;
use App\Filament\Staff\Resources\ClassPasses\ClassPassResource;
use App\Filament\Staff\Resources\ClassPassTypes\ClassPassTypeResource;
use App\Filament\Staff\Resources\DiscountGroups\DiscountGroupResource;
use App\Filament\Staff\Resources\Expenses\ExpenseResource;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\Memberships\MembershipResource;
use App\Filament\Staff\Resources\PaymentLinks\PaymentLinkResource;
use App\Filament\Staff\Resources\Payments\PaymentResource;
use App\Filament\Staff\Resources\Plans\PlanResource;
use App\Filament\Staff\Resources\PromoCodes\PromoCodeResource;
use App\Filament\Staff\Resources\RepeatingExpenses\RepeatingExpenseResource;
use App\Filament\Staff\Resources\TrainingPackages\TrainingPackageResource;
use App\Filament\Staff\Resources\TrainingPacks\TrainingPackResource;
use Closure;

/**
 * A money log record as a line in the staff member's language, and the page
 * of what it was about (ADR 0046). Records keep what they showed when written:
 * amounts as written, dates as "2026-11-28".
 */
final class ActivityText
{
    public static function of(ActivityRecord $record): string
    {
        $details = $record->details;
        $text = fn (string $key): string => isset($details[$key]) ? (string) $details[$key] : '';
        $date = fn (string $key): string => $text($key) === '' ? '' : Dates::short($text($key));
        $method = fn (): string => Badges::label(PaymentMethod::tryFrom($text('method')));

        $line = match ($record->action) {
            ActivityAction::PaymentReceived => __('Receipt :receipt: :amount by :method, paid on :paid_on', ['receipt' => $text('receipt'), 'amount' => $text('amount'), 'method' => $method(), 'paid_on' => $date('paid_on')]),
            ActivityAction::PaymentRefunded => __('Refund, receipt :receipt: :amount by :method', ['receipt' => $text('receipt'), 'amount' => $text('amount'), 'method' => $method()]),
            ActivityAction::PaymentVoided => __('Receipt :receipt of :amount voided: :reason', ['receipt' => $text('receipt'), 'amount' => $text('amount'), 'reason' => $text('reason')]),
            ActivityAction::MembershipSold => __(':plan from :starts_on at :price', ['plan' => $text('plan'), 'starts_on' => $date('starts_on'), 'price' => $text('price')])
                .(($details['discounted'] ?? false) === true ? ' '.__('(plan price :plan_price; :reason)', ['plan_price' => $text('plan_price'), 'reason' => $text('discount_reason') === '' ? __('no reason given') : $text('discount_reason')]) : ''),
            ActivityAction::MembershipCancelled => __(':plan at :price cancelled: :reason', ['plan' => $text('plan'), 'price' => $text('price'), 'reason' => $text('reason')]),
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
            ActivityAction::CashCounted => __('Counted :counted, should have had :expected', ['counted' => $text('counted'), 'expected' => $text('expected')])
                .($text('note') === '' ? '' : ': '.$text('note')),
            ActivityAction::CashFloatSet => $text('was_float') === ''
                ? __('Opening float at :branch set to :float', ['branch' => $text('branch'), 'float' => $text('float')])
                : __('Opening float at :branch changed from :was to :float', ['branch' => $text('branch'), 'was' => $text('was_float'), 'float' => $text('float')]),
            ActivityAction::CashCountChecked => __('Checked a count of :counted', ['counted' => $text('counted')])
                .($text('note') === '' ? '' : ': '.$text('note')),
            ActivityAction::ExpenseRecorded => __(':category: :amount by :method, paid on :paid_on', ['category' => $text('category'), 'amount' => $text('amount'), 'method' => $method(), 'paid_on' => $date('paid_on')])
                .($text('payee') === '' ? '' : ' · '.$text('payee')),
            ActivityAction::ExpenseVoided => __(':category expense of :amount voided: :reason', ['category' => $text('category'), 'amount' => $text('amount'), 'reason' => $text('reason')]),
            ActivityAction::RepeatingExpenseStarted => __(':category: :amount every month on day :day, from :starts_on', ['category' => $text('category'), 'amount' => $text('amount'), 'day' => $text('day'), 'starts_on' => $date('starts_on')]),
            ActivityAction::RepeatingExpenseChanged => __(':category every month changed from :from to :to', ['category' => $text('category'), 'from' => $text('from'), 'to' => $text('to')]),
            ActivityAction::RepeatingExpenseStopped => __(':category of :amount every month stopped', ['category' => $text('category'), 'amount' => $text('amount')]),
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
     * The page of what the record was about, if staff can open it.
     */
    public static function urlOf(ActivityRecord $record): ?string
    {
        return match ($record->subject_type) {
            'payment' => PaymentResource::getUrl('view', ['record' => $record->subject_id]),
            'payment_link' => PaymentLinkResource::getUrl('view', ['record' => $record->subject_id]),
            'membership' => MembershipResource::getUrl('view', ['record' => $record->subject_id]),
            'member' => MemberResource::getUrl('view', ['record' => $record->subject_id]),
            'plan' => PlanResource::getUrl('edit', ['record' => $record->subject_id]),
            'promo_code' => PromoCodeResource::getUrl('edit', ['record' => $record->subject_id]),
            'discount_group' => DiscountGroupResource::getUrl('edit', ['record' => $record->subject_id]),
            'cash_count' => CashCountResource::getUrl('index'),
            'branch' => BranchResource::getUrl('edit', ['record' => $record->subject_id]),
            'expense' => ExpenseResource::getUrl('view', ['record' => $record->subject_id]),
            'repeating_expense' => RepeatingExpenseResource::getUrl('index'),
            'training_pack' => TrainingPackResource::getUrl('view', ['record' => $record->subject_id]),
            'training_package' => TrainingPackageResource::getUrl('edit', ['record' => $record->subject_id]),
            'class_pass_type' => ClassPassTypeResource::getUrl('edit', ['record' => $record->subject_id]),
            'class_pass' => ClassPassResource::getUrl('view', ['record' => $record->subject_id]),
            default => null,
        };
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
}
