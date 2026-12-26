<?php

namespace App\Http\Requests\Api\V1\Me;

use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Members\CurrentMember;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Buy a class pass in the app (ADR 0057): at a branch where it is sold, at
 * its price, through the gym's Chapa account. The pass starts the day the
 * payment is confirmed.
 */
class BuyClassPassRequest extends FormRequest
{
    /**
     * Refused when the gym's platform plan no longer includes it (ADR 0081).
     */
    public function authorize(): bool
    {
        app(Packages::class)->requireForMembers(Feature::Classes);

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['required', 'integer'],
            'promo_code' => ['nullable', 'string', 'max:30'],
        ];
    }

    /**
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $branch = $this->branch();

                match (true) {
                    ! ChapaAccount::takesNewPayments() => $validator->errors()->add('chapa_account', 'This gym doesn\'t take online payments yet.'),
                    $branch === null || ! ClassPassType::query()->onSaleAt($branch->id)->whereKey($this->passType()->id)->exists() => $validator->errors()->add('branch_id', 'This class pass isn\'t sold at that branch.'),
                    ! $this->passType()->price->isPositive() => $validator->errors()->add('class_pass_type', 'This class pass is free. Get it at the desk.'),
                    default => null,
                };
            },
        ];
    }

    public function member(): Member
    {
        return app(CurrentMember::class)->get();
    }

    /**
     * The gym's class pass type in the URL. An archived one isn't found.
     */
    public function passType(): ClassPassType
    {
        return once(fn (): ClassPassType => ClassPassType::query()->findOrFail((int) $this->route('class_pass_type')));
    }

    public function branch(): ?Branch
    {
        return once(fn (): ?Branch => Branch::query()->find($this->integer('branch_id')));
    }

    /**
     * The member's open link to buy a plan, training or a class pass, if they started buying one.
     */
    public function openPurchase(): ?PaymentLink
    {
        return once(fn (): ?PaymentLink => PaymentLink::query()->whereBelongsTo($this->member())->purchases()->pending()->first());
    }

    public function chapaAccount(): ChapaAccount
    {
        return ChapaAccount::query()->firstOrFail();
    }
}
