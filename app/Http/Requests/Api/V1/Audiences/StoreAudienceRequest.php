<?php

namespace App\Http\Requests\Api\V1\Audiences;

use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreAudienceRequest extends FormRequest
{
    /**
     * Owners and managers save audiences (ADR 0065).
     */
    public function authorize(): Response|bool
    {
        return Gate::inspect('create', Audience::class);
    }

    /**
     * A name, and rules with the Members list's filters: at least one.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            ...$this->rulesRules(required: true),
        ];
    }

    /**
     * The rules sent.
     */
    public function audienceRules(): AudienceRules
    {
        return AudienceRules::fromArray((array) $this->input('rules', []));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function rulesRules(bool $required): array
    {
        $gymId = app(CurrentOrganization::class)->id();

        return [
            'rules' => [$required ? 'required' : 'sometimes', 'array:home_branch_id,membership_today,discount_group_id,gender,registered_from,registered_to,owes,to_win_back,missed_classes,sent_by_a_member,late_with_a_part'],
            'rules.home_branch_id' => ['nullable', 'integer', Rule::in(app(CurrentStaff::class)->get()->branchesWorkedAt()->modelKeys())],
            'rules.membership_today' => ['nullable', Rule::in(AudienceRules::MEMBERSHIP_TODAY)],
            'rules.discount_group_id' => ['nullable', 'integer', Rule::exists((new DiscountGroup)->getTable(), 'id')->where('organization_id', $gymId)],
            'rules.gender' => ['nullable', Rule::in(AudienceRules::GENDERS)],
            'rules.registered_from' => ['nullable', 'date_format:Y-m-d'],
            'rules.registered_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:rules.registered_from'],
            'rules.owes' => ['sometimes', 'boolean'],
            'rules.to_win_back' => ['sometimes', 'boolean'],
            'rules.missed_classes' => ['sometimes', 'boolean'],
            'rules.sent_by_a_member' => ['sometimes', 'boolean'],
            'rules.late_with_a_part' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Rules that narrow nothing are not an audience.
     *
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->has('rules') && $validator->errors()->isEmpty() && $this->audienceRules()->isEmpty()) {
                    $validator->errors()->add('rules', 'Set at least one filter.');
                }
            },
        ];
    }
}
