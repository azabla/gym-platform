<?php

declare(strict_types=1);

namespace App\Domains\Billing\Exceptions;

use App\Domains\Shared\Money\Money;
use DomainException;

/**
 * A payment, refund or void that the membership's money doesn't allow. The
 * refusal checks on Payment decide: requests report a refusal as a 422, and
 * the domain methods check again with the membership locked, in case another
 * desk got in first. The field names the request field the message belongs to.
 */
final class PaymentRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function membershipCancelled(): self
    {
        return new self(__('This membership is cancelled, so nothing is due on it.'), 'membership');
    }

    public static function moreThanBalanceDue(Money $balanceDue): self
    {
        return new self($balanceDue->isPositive()
            ? __('Only :amount is still due on this membership.', ['amount' => $balanceDue->format()])
            : __('Nothing is due on this membership.'), 'amount');
    }

    public static function trainingCancelled(): self
    {
        return new self(__('This training is cancelled, so nothing is due on it.'), 'training_pack');
    }

    public static function classPassCancelled(): self
    {
        return new self(__('This class pass is cancelled, so nothing is due on it.'), 'class_pass');
    }

    public static function classPassNotCancelled(): self
    {
        return new self(__('Only a cancelled class pass can be refunded. Cancel it first.'), 'class_pass');
    }

    public static function invoiceCancelled(): self
    {
        return new self(__('This invoice is cancelled, so nothing is due on it.'), 'invoice');
    }

    public static function invoiceNotCancelled(): self
    {
        return new self(__('Only a cancelled invoice can be refunded. Cancel it first.'), 'invoice');
    }

    public static function trainingNotCancelled(): self
    {
        return new self(__('Only cancelled training can be refunded. Cancel it first.'), 'training_pack');
    }

    public static function membershipNotCancelled(): self
    {
        return new self(__('Only a cancelled membership can be refunded. Cancel it first.'), 'membership');
    }

    public static function moreThanAmountPaid(Money $amountPaid): self
    {
        return new self($amountPaid->isPositive()
            ? __('Only :amount has been paid towards this membership.', ['amount' => $amountPaid->format()])
            : __('Nothing has been paid towards this membership.'), 'amount');
    }

    /**
     * Refunding more than a change of plan left to give back (ADR 0078).
     */
    public static function moreThanLeftToRefund(Money $leftToRefund): self
    {
        return new self($leftToRefund->isPositive()
            ? __('Only :amount is left to refund on this membership.', ['amount' => $leftToRefund->format()])
            : __('Nothing is left to refund on this membership.'), 'amount');
    }

    public static function creditNeedsAManager(Money $leftToRefund): self
    {
        return new self(__('This change leaves :amount to give back, so an owner or manager has to make it.', ['amount' => $leftToRefund->format()]), 'plan_id');
    }

    public static function movedBetweenPlans(): self
    {
        return new self(__('This moved money to a new plan when the membership was changed, so it can\'t be voided on its own.'), 'payment');
    }

    public static function movedToTheNewPlan(): self
    {
        return new self(__('Part of this payment moved to the plan the membership was changed to, so it can\'t be voided.'), 'payment');
    }

    public static function saleVoided(): self
    {
        return new self(__('This sale is voided, so nothing is due on it.'), 'sale');
    }

    public static function voidTheSale(): self
    {
        return new self(__('This pays for a shop sale. Void the sale instead, so its stock goes back.'), 'payment');
    }

    public static function alreadyVoided(): self
    {
        return new self(__('This payment is already voided.'), 'payment');
    }

    public static function noChapaAccount(): self
    {
        return new self(__('Connect the gym\'s Chapa account first.'), 'chapa_account');
    }

    public static function linkAlreadyOpen(): self
    {
        return new self(__('This membership already has an open payment link. Cancel it to create a new one.'), 'membership');
    }

    public static function trainingLinkAlreadyOpen(): self
    {
        return new self(__('This training already has an open payment link. Cancel it to create a new one.'), 'training_pack');
    }

    public static function classPassLinkAlreadyOpen(): self
    {
        return new self(__('This class pass already has an open payment link. Cancel it to create a new one.'), 'class_pass');
    }

    public static function nothingDueOnClassPass(): self
    {
        return new self(__('Nothing is due on this class pass.'), 'amount');
    }

    public static function invoiceLinkAlreadyOpen(): self
    {
        return new self(__('This invoice already has an open payment link. Cancel it to create a new one.'), 'invoice');
    }

    public static function nothingDueOnInvoice(): self
    {
        return new self(__('Nothing is due on this invoice.'), 'amount');
    }

    public static function nothingDueOnTraining(): self
    {
        return new self(__('Nothing is due on this training.'), 'amount');
    }

    public static function noRefundNeeded(): self
    {
        return new self(__('Only a link needing a refund can be marked refunded.'), 'payment_link');
    }

    public static function linkNotOpen(): self
    {
        return new self(__('Only an open link can be texted to the member.'), 'payment_link');
    }

    public static function textedAMomentAgo(): self
    {
        return new self(__('The link was texted to the member a moment ago. Wait a few minutes before sending it again.'), 'payment_link');
    }

    public static function nothingDue(): self
    {
        return new self(__('Nothing is due on this membership.'), 'amount');
    }

    public static function voidLeavesMoreRefundedThanPaid(): self
    {
        return new self(__('Voiding this payment would leave more refunded than paid. Void the refund first.'), 'payment');
    }

    public static function payTheInvoice(): self
    {
        return new self(__('This sale is on an invoice. Take the payment on the invoice.'), 'sale');
    }
}
