<?php

namespace App\Http\Requests\Api\V1\Me;

use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Members\CurrentMember;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Buy a training package in the app (ADR 0053): at a branch where it is sold,
 * with a trainer who trains there, at its price, through the gym's Chapa
 * account. The training starts the day the payment is confirmed.
 */
class BuyTrainingRequest extends FormRequest
{
    /**
     * Refused when the gym's platform plan no longer includes it (ADR 0081).
     */
    public function authorize(): bool
    {
        app(Packages::class)->requireForMembers(Feature::Training);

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
            'trainer_staff_id' => ['required', 'integer'],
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
                $trainer = $this->trainer();

                match (true) {
                    ! ChapaAccount::takesNewPayments() => $validator->errors()->add('chapa_account', 'This gym doesn\'t take online payments yet.'),
                    $branch === null || ! TrainingPackage::query()->onSaleAt($branch->id)->whereKey($this->package()->id)->exists() => $validator->errors()->add('branch_id', 'This training isn\'t sold at that branch.'),
                    $trainer === null || ! TrainingPack::canTrainAt($trainer, $branch) => $validator->errors()->add('trainer_staff_id', 'Choose a trainer who works at that branch.'),
                    ! $this->package()->price->isPositive() => $validator->errors()->add('training_package', 'This training is free. Get it at the desk.'),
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
     * The gym's training package in the URL. An archived one isn't found.
     */
    public function package(): TrainingPackage
    {
        return once(fn (): TrainingPackage => TrainingPackage::query()->findOrFail((int) $this->route('training_package')));
    }

    public function branch(): ?Branch
    {
        return once(fn (): ?Branch => Branch::query()->find($this->integer('branch_id')));
    }

    public function trainer(): ?Staff
    {
        return once(fn (): ?Staff => Staff::query()->find($this->integer('trainer_staff_id')));
    }

    /**
     * The member's open link to buy a plan or training, if they started buying one.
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
