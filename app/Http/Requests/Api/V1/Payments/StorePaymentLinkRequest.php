<?php

namespace App\Http\Requests\Api\V1\Payments;

use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Http\Requests\Api\V1\Payments\Concerns\TakesMoneyForAMembership;
use App\Rules\ValidMoneyAmount;
use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class StorePaymentLinkRequest extends FormRequest
{
    use TakesMoneyForAMembership;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): Response
    {
        return Gate::inspect('create', PaymentLink::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'amount' => ['nullable', 'bail', new ValidMoneyAmount, $this->moreThanZero()],
            'branch_id' => ['required', 'bail', 'integer', $this->branchTheStaffMemberWorksAt()],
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
            'branch_id.required' => 'Choose the branch this payment is for.',
        ];
    }

    /**
     * The gym must have connected Chapa, the membership or training must not
     * have an open link already, and it must still be owed the amount
     * (PaymentLink::refusalToOpen() and refusalToOpenForTraining()).
     *
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $paidFor = $this->paidFor();
                $refusal = match (true) {
                    $paidFor instanceof TrainingPack => PaymentLink::refusalToOpenForTraining($paidFor, $this->amount()),
                    $paidFor instanceof ClassPass => PaymentLink::refusalToOpenForClassPass($paidFor, $this->amount()),
                    $paidFor instanceof Invoice => PaymentLink::refusalToOpenForInvoice($paidFor, $this->amount()),
                    default => PaymentLink::refusalToOpen($paidFor, $this->amount()),
                };

                if ($refusal !== null) {
                    $validator->errors()->add($refusal->field, $refusal->getMessage());
                }
            },
        ];
    }

    /**
     * The amount sent, or else everything still due on the membership.
     */
    public function amount(): Money
    {
        if ($this->filled('amount')) {
            return Money::of($this->string('amount')->toString(), $this->currencyOfPaidFor());
        }

        return Payment::balanceOf($this->paidFor())->balanceDue;
    }

    public function chapaAccount(): ChapaAccount
    {
        return ChapaAccount::query()->firstOrFail();
    }

    protected function prepareForValidation(): void
    {
        $this->useTheOnlyBranchByDefault();
    }
}
