<?php

namespace Database\Factories;

use App\Domains\Billing\Models\AgreedPart;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentAgreement>
 */
class PaymentAgreementFactory extends Factory
{
    protected $model = PaymentAgreement::class;

    /**
     * Define the model's default state.
     *
     * An agreement about a new membership, made today by a staff member of
     * its gym, with no parts; add them with withParts(). Tests of agreeing
     * itself use PaymentAgreement::agree().
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'membership_id' => Membership::factory(),
            'organization_id' => fn (array $attributes) => Membership::query()->acrossOrganizations()->findOrFail($attributes['membership_id'])->organization_id,
            'member_id' => fn (array $attributes) => Membership::query()->acrossOrganizations()->findOrFail($attributes['membership_id'])->member_id,
            'agreed_by_staff_id' => fn (array $attributes) => Staff::factory()->state(['organization_id' => $attributes['organization_id']]),
            'agreed_on' => fn () => CarbonImmutable::today(),
        ];
    }

    /**
     * About the sale given.
     */
    public function about(Membership|TrainingPack|ClassPass $sale): static
    {
        return $this->state([
            'membership_id' => $sale instanceof Membership ? $sale->id : null,
            'training_pack_id' => $sale instanceof TrainingPack ? $sale->id : null,
            'class_pass_id' => $sale instanceof ClassPass ? $sale->id : null,
            'organization_id' => $sale->organization_id,
            'member_id' => $sale->member_id,
        ]);
    }

    /**
     * With a part for each day and amount: ['2026-12-01' => '500'].
     *
     * @param  array<string, string>  $parts
     */
    public function withParts(array $parts): static
    {
        return $this->afterCreating(function (PaymentAgreement $agreement) use ($parts): void {
            $number = 0;

            foreach ($parts as $dueOn => $amount) {
                (new AgreedPart)->forceFill([
                    'organization_id' => $agreement->organization_id,
                    'payment_agreement_id' => $agreement->id,
                    'number' => ++$number,
                    'due_on' => $dueOn,
                    'amount' => Money::of($amount),
                ])->save();
            }
        });
    }
}
