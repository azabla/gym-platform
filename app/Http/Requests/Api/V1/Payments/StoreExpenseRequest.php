<?php

namespace App\Http\Requests\Api\V1\Payments;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Billing\Receipts\ExpenseReceipt;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Recording an expense from the staff app (ADR 0047), with its receipt as an
 * optional file. No branch_id means the whole gym; the domain refuses what
 * the staff member may not record, as a 422.
 */
class StoreExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Expense::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('organization_id', $this->organizationId())],
            'amount' => ['required', new ValidMoneyAmount],
            'paid_on' => ['nullable', 'date_format:Y-m-d'],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('organization_id', $this->organizationId())],
            'payee' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
            'receipt' => ['nullable', 'file', 'max:'.intdiv(ExpenseReceipt::MAX_BYTES, 1024)],
            'from_drawer' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Whether it was paid from the drawer (ADR 0067): as sent, or by
     * default for cash at a branch.
     */
    public function fromDrawer(): bool
    {
        $cashAtABranch = $this->input('method') === PaymentMethod::Cash->value && $this->filled('branch_id');

        return $this->has('from_drawer') ? $this->boolean('from_drawer') : $cashAtABranch;
    }

    public function category(): ExpenseCategory
    {
        return ExpenseCategory::query()->withTrashed()->findOrFail($this->integer('expense_category_id'));
    }

    public function branch(): ?Branch
    {
        return $this->filled('branch_id') ? Branch::query()->findOrFail($this->integer('branch_id')) : null;
    }

    public function paidOn(CarbonImmutable $today): CarbonImmutable
    {
        return $this->filled('paid_on') ? CarbonImmutable::parse($this->string('paid_on')->toString()) : $today;
    }

    private function organizationId(): int
    {
        return (int) app(CurrentOrganization::class)->get()->getKey();
    }
}
