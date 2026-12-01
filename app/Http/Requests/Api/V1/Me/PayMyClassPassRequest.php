<?php

namespace App\Http\Requests\Api\V1\Me;

use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Members\CurrentMember;
use App\Domains\Shared\Money\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Pay what is owed on one of the signed-in member's class passes through
 * Chapa (ADR 0057), as PayMyTrainingRequest does for training: its open
 * link, or a new one for everything still due.
 */
class PayMyClassPassRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $problem = $this->problem();

                if ($problem !== null) {
                    $validator->errors()->add($problem[0], $problem[1]);
                }
            },
        ];
    }

    /**
     * The signed-in member's class pass in the URL. Another member's isn't found.
     */
    public function pass(): ClassPass
    {
        return once(fn (): ClassPass => ClassPass::query()
            ->where('member_id', app(CurrentMember::class)->get()->id)
            ->findOrFail((int) $this->route('class_pass')));
    }

    /**
     * The pass's open payment link, if staff or the member created one.
     */
    public function openPaymentLink(): ?PaymentLink
    {
        return once(fn (): ?PaymentLink => PaymentLink::query()->whereBelongsTo($this->pass())->whereNull('class_pass_type_id')->pending()->first());
    }

    /**
     * What the open link asks for, or else everything still due.
     */
    public function amount(): Money
    {
        return once(function (): Money {
            $openPaymentLink = $this->openPaymentLink();

            return $openPaymentLink !== null ? $openPaymentLink->amount : Payment::balanceOf($this->pass())->balanceDue;
        });
    }

    public function chapaAccount(): ChapaAccount
    {
        return ChapaAccount::query()->firstOrFail();
    }

    /**
     * @return array{0: string, 1: string}|null the field and the message, or null when the pass can be paid
     */
    private function problem(): ?array
    {
        $openPaymentLink = $this->openPaymentLink();

        if ($openPaymentLink === null && ! ChapaAccount::query()->exists()) {
            return ['chapa_account', 'This gym doesn\'t take online payments yet.'];
        }

        $refusal = Payment::refusalToReceive($this->pass(), $this->amount());

        if ($refusal !== null && $openPaymentLink !== null && $this->pass()->cancelled_at === null) {
            return ['class_pass', 'This class pass has an open payment link for more than is due now. Ask the gym to cancel it.'];
        }

        if ($refusal !== null) {
            return [$refusal->field, $refusal->getMessage()];
        }

        return $this->amount()->isPositive() ? null : ['class_pass', 'Nothing is due on this class pass.'];
    }
}
