<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * How much a member pays in the app on a membership, training or a class
 * pass (ADR 0077): `pay` is `due_now`, what is late or due today or else the
 * next agreed part, or `all`, everything owed. Without it, its open link as
 * it is or everything owed. When the link the member opened asks for another
 * amount than chosen, it makes way for a new one; one staff made stays.
 */
trait ChoosesWhatToPay
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // How much to pay: what is due now of the parts agreed, or all that is owed.
            'pay' => ['sometimes', Rule::in(['due_now', 'all'])],
        ];
    }

    /**
     * The open link to pay with, if staff or the member created one and it
     * needn't make way for another amount.
     */
    public function openPaymentLink(): ?PaymentLink
    {
        return $this->paymentLinkToReplace() === null ? $this->paymentLinkOpenNow() : null;
    }

    /**
     * The member's own open link when they now chose another amount, to
     * cancel before a new one is opened.
     */
    public function paymentLinkToReplace(): ?PaymentLink
    {
        $link = $this->paymentLinkOpenNow();

        return $link !== null && $this->filled('pay') && $link->created_by_staff_id === null && ! $link->amount->equals($this->amountChosen())
            ? $link
            : null;
    }

    /**
     * What the member pays: what the open link asks for, or else what they
     * chose.
     */
    public function amount(): Money
    {
        return $this->openPaymentLink()->amount ?? $this->amountChosen();
    }

    /**
     * What is paid for, one of the signed-in member's.
     */
    abstract protected function paysFor(): Membership|TrainingPack|ClassPass;

    abstract protected function findOpenPaymentLink(): ?PaymentLink;

    private function paymentLinkOpenNow(): ?PaymentLink
    {
        return once(fn (): ?PaymentLink => $this->findOpenPaymentLink());
    }

    private function amountChosen(): Money
    {
        return once(fn (): Money => $this->input('pay') === 'due_now'
            ? PaymentAgreement::dueNowOn($this->paysFor())
            : Payment::balanceOf($this->paysFor())->balanceDue);
    }
}
