<?php

declare(strict_types=1);

namespace App\Domains\Activity\Enums;

/**
 * What was done with a gym's money (ADR 0046).
 */
enum ActivityAction: string
{
    case PaymentReceived = 'payment_received';
    case PaymentRefunded = 'payment_refunded';
    case PaymentVoided = 'payment_voided';
    case MembershipSold = 'membership_sold';
    case MembershipCancelled = 'membership_cancelled';
    case MembershipChanged = 'membership_changed';
    case MembershipFrozen = 'membership_frozen';
    case MembershipExtendedForPause = 'membership_extended_for_pause';
    case MemberDataCopied = 'member_data_copied';
    case DiscountGiven = 'discount_given';
    case DiscountRemoved = 'discount_removed';
    case PaymentLinkCancelled = 'payment_link_cancelled';
    case PaymentLinkRefunded = 'payment_link_refunded';
    case PlanPriced = 'plan_priced';
    case PromoCodeSaved = 'promo_code_saved';
    case DiscountGroupSaved = 'discount_group_saved';
    case ReferralTermsSet = 'referral_terms_set';
    case AgreementLimitsSet = 'agreement_limits_set';
    case GymRulesSet = 'gym_rules_set';
    case BranchRulesSet = 'branch_rules_set';
    case FeatureHidden = 'feature_hidden';
    case FeatureShown = 'feature_shown';
    case PartsAgreed = 'parts_agreed';
    case AgreementEnded = 'agreement_ended';
    case CashCounted = 'cash_counted';
    case CashCountChecked = 'cash_count_checked';
    case CashFloatSet = 'cash_float_set';
    case ChargePriced = 'charge_priced';
    case MissedFeeLeftOff = 'missed_fee_left_off';
    case InvoiceRaised = 'invoice_raised';
    case InvoiceCancelled = 'invoice_cancelled';
    case RepeatingInvoiceStarted = 'repeating_invoice_started';
    case RepeatingInvoiceChanged = 'repeating_invoice_changed';
    case RepeatingInvoiceStopped = 'repeating_invoice_stopped';
    case ProductPriced = 'product_priced';
    case StockCounted = 'stock_counted';
    case ShopSaleRecorded = 'shop_sale_recorded';
    case ShopSaleVoided = 'shop_sale_voided';
    case CashHandedOver = 'cash_handed_over';
    case CashBanked = 'cash_banked';
    case CashHandoverConfirmed = 'cash_handover_confirmed';
    case CashHandoverCancelled = 'cash_handover_cancelled';
    case CashHandoverUnconfirmed = 'cash_handover_unconfirmed';
    case ExpenseRecorded = 'expense_recorded';
    case ExpenseVoided = 'expense_voided';
    case RepeatingExpenseStarted = 'repeating_expense_started';
    case RepeatingExpenseChanged = 'repeating_expense_changed';
    case RepeatingExpenseStopped = 'repeating_expense_stopped';
    case TrainingPackagePriced = 'training_package_priced';
    case TrainingPackSold = 'training_pack_sold';
    case TrainingPackCancelled = 'training_pack_cancelled';
    case TrainerRateSet = 'trainer_rate_set';
    case ClassPassTypePriced = 'class_pass_type_priced';
    case ClassPassSold = 'class_pass_sold';
    case ClassPassCancelled = 'class_pass_cancelled';
    case PayTermsSet = 'pay_terms_set';
    case PaySettingsSet = 'pay_settings_set';
    case PayApproved = 'pay_approved';
    case PaySentBack = 'pay_sent_back';
    case PayPaid = 'pay_paid';
    case PayPaymentUndone = 'pay_payment_undone';
    case AdvanceGiven = 'advance_given';
    case AdvanceCancelled = 'advance_cancelled';
    case PayTaxPaid = 'pay_tax_paid';
    case PayTaxUndone = 'pay_tax_undone';
    case RepeatingAmountStarted = 'repeating_amount_started';
    case RepeatingAmountChanged = 'repeating_amount_changed';
    case RepeatingAmountStopped = 'repeating_amount_stopped';
    case PayAccountEntered = 'pay_account_entered';
    case PayAccountConfirmed = 'pay_account_confirmed';
    case PayAccountRefused = 'pay_account_refused';
    case PayAccountRemoved = 'pay_account_removed';
    case BankFileMade = 'bank_file_made';
    case BankFileDownloaded = 'bank_file_downloaded';
    case BankFilePaid = 'bank_file_paid';
    case BankFileCancelled = 'bank_file_cancelled';

    public function label(): string
    {
        return match ($this) {
            self::PaymentReceived => 'Payment received',
            self::PaymentRefunded => 'Refund given',
            self::PaymentVoided => 'Payment voided',
            self::MembershipSold => 'Membership sold',
            self::MembershipCancelled => 'Membership cancelled',
            self::MembershipChanged => 'Plan changed',
            self::MembershipFrozen => 'Membership frozen',
            self::MembershipExtendedForPause => 'Membership extended for a pause',
            self::MemberDataCopied => 'Member\'s data downloaded',
            self::DiscountGiven => 'Discount given',
            self::DiscountRemoved => 'Discount removed',
            self::PaymentLinkCancelled => 'Payment link cancelled',
            self::PaymentLinkRefunded => 'Payment link refunded',
            self::PlanPriced => 'Plan price set',
            self::PromoCodeSaved => 'Promo code saved',
            self::DiscountGroupSaved => 'Discount group saved',
            self::ReferralTermsSet => 'Refer a friend changed',
            self::AgreementLimitsSet => 'Limits for paying in parts changed',
            self::BranchRulesSet => 'Branch\'s numbers changed',
            self::GymRulesSet => 'Gym\'s numbers changed',
            self::FeatureHidden => 'Part of the system switched off',
            self::FeatureShown => 'Part of the system switched on',
            self::PartsAgreed => 'Parts agreed',
            self::AgreementEnded => 'Parts agreement ended',
            self::CashCounted => 'Cash counted',
            self::CashCountChecked => 'Cash count checked',
            self::CashFloatSet => 'Opening float set',
            self::ChargePriced => 'Charge price set',
            self::MissedFeeLeftOff => 'Late cancel fee left off',
            self::InvoiceRaised => 'Invoice raised',
            self::InvoiceCancelled => 'Invoice cancelled',
            self::RepeatingInvoiceStarted => 'Repeating invoice started',
            self::RepeatingInvoiceChanged => 'Repeating invoice changed',
            self::RepeatingInvoiceStopped => 'Repeating invoice stopped',
            self::ProductPriced => 'Product price set',
            self::StockCounted => 'Stock counted',
            self::ShopSaleRecorded => 'Shop sale',
            self::ShopSaleVoided => 'Shop sale voided',
            self::CashHandedOver => 'Cash handed over',
            self::CashBanked => 'Cash banked',
            self::CashHandoverConfirmed => 'Cash handover confirmed',
            self::CashHandoverCancelled => 'Cash handover cancelled',
            self::CashHandoverUnconfirmed => 'Cash handover not confirmed',
            self::ExpenseRecorded => 'Expense recorded',
            self::ExpenseVoided => 'Expense voided',
            self::RepeatingExpenseStarted => 'Repeating expense started',
            self::RepeatingExpenseChanged => 'Repeating expense changed',
            self::RepeatingExpenseStopped => 'Repeating expense stopped',
            self::TrainingPackagePriced => 'Training package price set',
            self::TrainingPackSold => 'Training sold',
            self::TrainingPackCancelled => 'Training cancelled',
            self::TrainerRateSet => 'Trainer pay set',
            self::ClassPassTypePriced => 'Class pass price set',
            self::ClassPassSold => 'Class pass sold',
            self::ClassPassCancelled => 'Class pass cancelled',
            self::PayTermsSet => 'Staff pay set',
            self::PaySettingsSet => 'Staff pay settings changed',
            self::PayApproved => 'Staff pay approved',
            self::PaySentBack => 'Staff pay sent back',
            self::PayPaid => 'Staff paid',
            self::PayPaymentUndone => 'Staff payment undone',
            self::AdvanceGiven => 'Salary advance given',
            self::AdvanceCancelled => 'Salary advance cancelled',
            self::PayTaxPaid => 'Tax or pension paid over',
            self::PayTaxUndone => 'Tax or pension payment undone',
            self::RepeatingAmountStarted => 'Repeating pay amount started',
            self::RepeatingAmountChanged => 'Repeating pay amount changed',
            self::RepeatingAmountStopped => 'Repeating pay amount stopped',
            self::PayAccountEntered => 'Staff bank account entered',
            self::PayAccountConfirmed => 'Staff bank account confirmed',
            self::PayAccountRefused => 'Staff bank account refused',
            self::PayAccountRemoved => 'Staff bank account removed',
            self::BankFileMade => 'Bank file made',
            self::BankFileDownloaded => 'Bank file downloaded',
            self::BankFilePaid => 'Bank file marked paid',
            self::BankFileCancelled => 'Bank file cancelled',
        };
    }

    /**
     * What staff are paid, which only owners and accountants see (ADR 0080).
     *
     * @return list<self>
     */
    public static function aboutStaffPay(): array
    {
        return [self::PayTermsSet, self::PaySettingsSet, self::PayApproved, self::PaySentBack, self::PayPaid, self::PayPaymentUndone, self::AdvanceGiven, self::AdvanceCancelled, self::PayTaxPaid, self::PayTaxUndone, self::RepeatingAmountStarted, self::RepeatingAmountChanged, self::RepeatingAmountStopped, self::PayAccountEntered, self::PayAccountConfirmed, self::PayAccountRefused, self::PayAccountRemoved, self::BankFileMade, self::BankFileDownloaded, self::BankFilePaid, self::BankFileCancelled];
    }

    /**
     * What was spent. The whole gym's, not one branch's, is seen only by
     * owners and accountants, as the expenses themselves are (ADR 0047).
     *
     * @return list<self>
     */
    public static function aboutExpenses(): array
    {
        return [self::ExpenseRecorded, self::ExpenseVoided, self::RepeatingExpenseStarted, self::RepeatingExpenseChanged, self::RepeatingExpenseStopped];
    }

    /**
     * Actions an owner always wants to look at: money given back or taken off.
     */
    public function isAlwaysFlagged(): bool
    {
        return in_array($this, [self::PaymentRefunded, self::PaymentVoided, self::MembershipCancelled, self::PaymentLinkRefunded, self::ExpenseVoided, self::TrainingPackCancelled, self::ClassPassCancelled, self::CashHandoverCancelled, self::CashHandoverUnconfirmed, self::InvoiceCancelled, self::PayPaymentUndone, self::AdvanceCancelled, self::PayTaxUndone], true);
    }
}
