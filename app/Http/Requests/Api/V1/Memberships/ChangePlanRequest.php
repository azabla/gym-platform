<?php

namespace App\Http\Requests\Api\V1\Memberships;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Models\Payment;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Shared\Money\Money;
use App\Http\Requests\Api\V1\Payments\Concerns\TakesMoneyForAMembership;
use App\Rules\ValidMoneyAmount;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Changing the plan, and taking what is left to pay, or some of it, with it:
 * a payment today, as at the desk (ADR 0078).
 */
class ChangePlanRequest extends QuotePlanChangeRequest
{
    use TakesMoneyForAMembership;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'payment' => ['nullable', 'array:amount,method,reference,branch_id'],
            'payment.amount' => ['required_with:payment', 'bail', new ValidMoneyAmount, $this->moreThanZero()],
            'payment.method' => ['required_with:payment', Rule::in(array_map(fn (PaymentMethod $method): string => $method->value, PaymentMethod::forTheDesk()))],
            'payment.reference' => [
                Rule::requiredIf(fn (): bool => $this->paymentMethod()?->hasReference() ?? false),
                Rule::prohibitedIf(fn (): bool => $this->paymentMethod() === PaymentMethod::Cash),
                'nullable',
                'bail',
                'string',
                'max:100',
                $this->notRecordedAlready(),
            ],
            'payment.branch_id' => ['required_with:payment', 'bail', 'integer', $this->branchTheStaffMemberWorksAt()],
        ];
    }

    /**
     * Get the custom messages for the validator's rules.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'payment.method.in' => 'Take it in cash, Telebirr, CBE Birr or by bank transfer.',
            'payment.reference.required' => 'Enter the transaction number from the payment confirmation.',
            'payment.reference.prohibited' => 'A cash payment has no transaction number.',
            'payment.branch_id.required_with' => 'Choose the branch where the money was taken.',
        ];
    }

    /**
     * No more can be paid than the new plan costs after the credit.
     *
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            ...parent::after(),
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty() || ! $this->takesAPayment()) {
                    return;
                }

                $toPay = $this->quote()->toPay;

                if ($this->amount()->isGreaterThan($toPay)) {
                    $validator->errors()->add('payment.amount', PaymentRefused::moreThanBalanceDue($toPay)->getMessage());
                }
            },
        ];
    }

    public function takesAPayment(): bool
    {
        return is_array($this->input('payment')) && $this->input('payment') !== [];
    }

    public function amount(): Money
    {
        return Money::of($this->string('payment.amount')->toString(), $this->currencyOfPaidFor());
    }

    /**
     * The method that was sent, if it is one we know.
     */
    public function paymentMethod(): ?PaymentMethod
    {
        $method = $this->input('payment.method');

        return is_string($method) ? PaymentMethod::tryFrom($method) : null;
    }

    /**
     * The transaction number, as it is stored, or null for cash.
     */
    public function reference(): ?string
    {
        return $this->filled('payment.reference') ? $this->string('payment.reference')->toString() : null;
    }

    /**
     * Where the payment was taken.
     */
    public function branch(): Branch
    {
        return Branch::query()->findOrFail($this->integer('payment.branch_id'));
    }

    /**
     * Transaction numbers are compared without spaces and in capitals. Staff
     * who work at only one branch take the money there unless they say otherwise.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->takesAPayment()) {
            return;
        }

        $payment = (array) $this->input('payment');

        if (is_string($payment['reference'] ?? null)) {
            $payment['reference'] = Payment::tidyReference($payment['reference']) ?: null;
        }

        $branchesWorkedAt = $this->staff()->branchesWorkedAt();

        if (blank($payment['branch_id'] ?? null) && $branchesWorkedAt->count() === 1) {
            $payment['branch_id'] = $branchesWorkedAt->sole()->id;
        }

        $this->merge(['payment' => $payment]);
    }

    private function notRecordedAlready(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $method = $this->paymentMethod();
            $payment = $method === null ? null : Payment::recordedWithReference($method, (string) $value);

            if ($payment !== null) {
                $fail("This transaction number is already recorded, on receipt {$payment->receipt_number}.");
            }
        };
    }
}
