<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Enums\PayAccountStatus;
use App\Domains\Payroll\Models\PayAccount;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The bank account staff are paid to, in the staff app (ADR 0086): everyone
 * enters their own, and owners confirm or refuse those that wait. What the
 * rules refuse is a 422 on the field.
 */
class PayAccountController extends Controller
{
    public function __construct(private CurrentStaff $currentStaff) {}

    /**
     * The staff member's own accounts: the one `in_use`, the one `waiting`
     * for an owner and the last one `refused` with its `refuse_reason`, each
     * null when there is none, and the `banks` to choose from.
     */
    public function mine(): JsonResponse
    {
        $staff = $this->currentStaff->get();
        Gate::authorize('seePayAccount', [PayAccount::class, $staff]);

        return response()->json([
            'data' => $this->ofOne($staff),
            'banks' => array_map(fn (Bank $bank): array => ['value' => $bank->value, 'name' => __($bank->label())], Bank::cases()),
        ]);
    }

    /**
     * Enter one's own account. It waits for an owner, and the one in use
     * stays until then; an owner's own is in use at once. `other_bank` names
     * the bank when `bank` is `other`, and `number_confirmation` is the
     * number typed again.
     */
    public function enter(Request $request): JsonResponse
    {
        $staff = $this->currentStaff->get();
        Gate::authorize('enterPayAccount', [PayAccount::class, $staff]);
        $request->validate([
            'bank' => ['required', Rule::enum(Bank::class)],
            'other_bank' => ['nullable', 'string', 'max:60'],
            'holder_name' => ['required', 'string', 'max:100'],
            'number' => ['required', 'string', 'max:40', 'confirmed'],
        ]);

        PayAccount::enter(
            $staff,
            Bank::from($request->string('bank')->toString()),
            $request->filled('other_bank') ? $request->string('other_bank')->toString() : null,
            $request->string('holder_name')->toString(),
            $request->string('number')->toString(),
            $staff,
        );

        return response()->json(['data' => $this->ofOne($staff)]);
    }

    /**
     * The accounts waiting for an owner, the oldest first, each with the
     * `staff` member and the one `in_use` now.
     */
    public function index(): JsonResponse
    {
        Gate::authorize('confirmPayAccount', PayAccount::class);
        $waiting = PayAccount::query()->with(['staff.user', 'enteredBy.user'])->where('status', PayAccountStatus::Waiting)->oldest('id')->get();
        $all = PayAccount::of(array_values($waiting->map(fn (PayAccount $account): int => $account->staff_id)->all()));

        return response()->json(['data' => $waiting->map(fn (PayAccount $account): array => [
            ...self::describe($account),
            'staff' => ['id' => $account->staff_id, 'name' => (string) $account->staff->user?->name, 'role' => $account->staff->role->value],
            'in_use' => ($inUse = $all[$account->staff_id][PayAccountStatus::InUse->value] ?? null) === null ? null : self::describe($inUse),
        ])->values()->all()]);
    }

    /**
     * Confirm an account, so pay goes to it from now on. 422 when it no
     * longer waits, and 404 when another was entered since.
     */
    public function confirm(PayAccount $payAccount): JsonResponse
    {
        Gate::authorize('confirmPayAccount', PayAccount::class);
        $payAccount->confirm($this->currentStaff->get());

        return response()->json(['data' => self::describe($payAccount)]);
    }

    /**
     * Refuse an account, with the `reason` the staff member reads.
     */
    public function refuse(Request $request, PayAccount $payAccount): JsonResponse
    {
        Gate::authorize('confirmPayAccount', PayAccount::class);
        $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $payAccount->refuse($this->currentStaff->get(), $request->string('reason')->toString());

        return response()->json(['data' => self::describe($payAccount)]);
    }

    /**
     * Take one's own account away.
     */
    public function remove(): Response
    {
        $staff = $this->currentStaff->get();
        Gate::authorize('removePayAccount', [PayAccount::class, $staff]);
        $accounts = PayAccount::of([$staff->id])[$staff->id];
        $account = $accounts[PayAccountStatus::InUse->value] ?? $accounts[PayAccountStatus::Waiting->value] ?? abort(Response::HTTP_NOT_FOUND);
        $account->remove($staff);

        return response()->noContent();
    }

    /**
     * @return array{in_use: array<string, string|int|null>|null, waiting: array<string, string|int|null>|null, refused: array<string, string|int|null>|null}
     */
    private function ofOne(Staff $staff): array
    {
        $accounts = PayAccount::of([$staff->id])[$staff->id];
        $one = fn (PayAccountStatus $status): ?array => isset($accounts[$status->value]) ? self::describe($accounts[$status->value]) : null;

        return ['in_use' => $one(PayAccountStatus::InUse), 'waiting' => $one(PayAccountStatus::Waiting), 'refused' => $one(PayAccountStatus::Refused)];
    }

    /**
     * @return array<string, string|int|null>
     */
    private static function describe(PayAccount $account): array
    {
        return [
            'id' => $account->id,
            'status' => $account->status->value,
            'bank' => $account->bank->value,
            'bank_name' => $account->bankName(),
            'holder_name' => $account->holder_name,
            'number' => $account->number,
            'entered_by' => (string) $account->enteredBy->user?->name,
            'entered_at' => $account->created_at->toIso8601String(),
            'refuse_reason' => $account->refuse_reason,
        ];
    }
}
