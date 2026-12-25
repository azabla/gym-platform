<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Payroll\PaidHow;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Payroll\Sheets\SalariesElsewhere;
use App\Domains\Shared\Money\Money;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\PayDetails;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Staff pay in the staff app (ADR 0080): owners and accountants see a month,
 * owners approve it, either marks it paid, and everyone sees what they were
 * paid themselves. Setting pay, preparing a month and giving advances are
 * done in the panel. What the rules refuse is a 422 on the field.
 */
class StaffPayController extends Controller
{
    public function __construct(private CurrentStaff $currentStaff, private CurrentOrganization $currentOrganization, private PaySheets $sheets) {}

    /**
     * What each person's pay comes to in ?month=YYYY-MM (this month by
     * default), by name, with the totals of those listed. Filters: ?status=
     * and ?branch_id=. An accountant of some branches gets those whose
     * branches are all theirs. `not_set` are those working here in the month
     * whose pay isn't set.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('seePay', MonthPay::class);
        $reader = $this->currentStaff->get();
        $request->validate([
            'status' => ['nullable', Rule::enum(MonthPayStatus::class)],
            'branch_id' => ['nullable', 'integer', Rule::in($reader->branchesWorkedAt()->modelKeys())],
        ]);

        $gym = $this->currentOrganization->get();
        $month = $this->monthIn($request, $gym);
        $people = MonthPay::people($gym, $month, $reader);
        $notSet = MonthPay::withoutPaySet($gym, $month, $reader);

        if ($request->filled('branch_id')) {
            $atBranch = Staff::query()->withTrashed()->atAnyOfBranches([$request->integer('branch_id')])->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            $people = $people->whereIn('id', $atBranch);
            $notSet = $notSet->whereIn('id', $atBranch);
        }

        $sheets = $this->sheets->of($gym, $month, $people, CarbonImmutable::now());

        if ($request->filled('status')) {
            $sheets = array_filter($sheets, fn (PaySheet $sheet): bool => $sheet->status->value === $request->string('status')->toString());
        }

        $paidElsewhere = SalariesElsewhere::naming($people, $month);

        return response()->json([
            'month' => $month->format('Y-m'),
            'totals' => [
                'earned' => self::total($sheets, fn (PaySheet $sheet): Money => $sheet->earned()),
                'taken_off' => self::total($sheets, fn (PaySheet $sheet): Money => $sheet->takenOff()),
                'net' => self::total($sheets, fn (PaySheet $sheet): Money => $sheet->net()),
                'income_tax' => self::total($sheets, fn (PaySheet $sheet): Money => $sheet->owedToTheAuthorities()['tax']),
                'pension' => self::total($sheets, fn (PaySheet $sheet): Money => $sheet->owedToTheAuthorities()['pension']),
                'gym_pension' => self::total($sheets, fn (PaySheet $sheet): Money => $sheet->owedToTheAuthorities()['gym_pension']),
            ],
            'data' => $people->filter(fn (Staff $person): bool => isset($sheets[$person->id]))
                ->map(fn (Staff $person): array => PayDetails::inShort($person, $sheets[$person->id], $paidElsewhere[$person->id] ?? null))
                ->values()->all(),
            'not_set' => $notSet->map(fn (Staff $person): array => ['id' => $person->id, 'name' => (string) $person->user?->name, 'role' => $person->role->value])->values()->all(),
        ]);
    }

    /**
     * One person's pay in ?month=YYYY-MM (this month by default) in full: the
     * lines that count, what is suggested (none once approved), and who sent,
     * approved and paid it. 404 when they aren't paid here that month.
     */
    public function show(Request $request, Staff $staff): JsonResponse
    {
        Gate::authorize('seePayOf', [MonthPay::class, $staff]);

        return $this->inFull($staff, $this->monthIn($request, $this->currentOrganization->get()));
    }

    /**
     * Approve what someone's month comes to, for owners, which fixes it.
     * `net` is the amount the owner was shown: if it changed since, it is a
     * 422 and nothing is approved. `agreed_in_writing` is needed when
     * `needs_agreement_in_writing`.
     */
    public function approve(Request $request, Staff $staff): JsonResponse
    {
        Gate::authorize('approvePay', MonthPay::class);
        Gate::authorize('seePayOf', [MonthPay::class, $staff]);
        $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'net' => ['required', new ValidMoneyAmount],
            'agreed_in_writing' => ['nullable', 'boolean'],
        ]);

        $month = $this->monthIn($request, $this->currentOrganization->get());
        MonthPay::approve($staff, $month, Money::of($request->string('net')->toString()), $request->boolean('agreed_in_writing'), $this->currentStaff->get());

        return $this->inFull($staff, $month);
    }

    /**
     * Record that someone's approved month was paid out, which adds the
     * expense, and tells them. `method` and `paid_on` (today at the latest)
     * are left out only when `net` is zero, as nothing is paid out then.
     */
    public function markPaid(Request $request, Staff $staff): JsonResponse
    {
        Gate::authorize('payPerson', [MonthPay::class, $staff]);
        $request->validate(['month' => ['required', 'date_format:Y-m']]);

        $gym = $this->currentOrganization->get();
        $month = $this->monthIn($request, $gym);
        $pay = $this->payOf($staff, $month);

        if ($pay?->approved_at === null) {
            throw PayRefused::notApprovedYet();
        }

        $pay->markPaid($pay->sheet()->net()->isPositive() ? $this->paidHow($request, $gym) : PaidHow::of($gym, $gym->today(), PaymentMethod::Cash), $this->currentStaff->get());

        return $this->inFull($staff, $month);
    }

    /**
     * The months the signed-in staff member was paid for, newest first, each
     * as on its payslip, and what is left to give back of their advances.
     */
    public function mine(): JsonResponse
    {
        Gate::authorize('seeOwnPay', MonthPay::class);
        $staffId = $this->currentStaff->get()->id;

        return response()->json([
            'advance_left' => SalaryAdvance::leftOf([$staffId])[$staffId],
            'data' => MonthPay::query()->with('lines')
                ->where('staff_id', $staffId)
                ->whereNotNull('paid_at')
                ->orderByDesc('month')
                ->get()
                ->map(fn (MonthPay $pay): array => PayDetails::payslip($pay))
                ->values()->all(),
        ]);
    }

    private function inFull(Staff $staff, CarbonImmutable $month): JsonResponse
    {
        $gym = $this->currentOrganization->get();
        // As the list has them, so someone who left before the month isn't found.
        $person = MonthPay::people($gym, $month, $this->currentStaff->get())->firstWhere('id', $staff->id);
        $sheet = $person === null ? null : $this->sheets->for($person, $month, CarbonImmutable::now());

        if ($person === null || $sheet === null) {
            abort(404);
        }

        return response()->json([
            'month' => $month->format('Y-m'),
            'data' => PayDetails::inFull(
                $person,
                $sheet,
                SalariesElsewhere::naming(collect([$person]), $month)[$person->id] ?? null,
                $this->payOf($person, $month)?->load(PayDetails::RELATIONS),
                $gym->timezone,
            ),
        ]);
    }

    private function payOf(Staff $person, CarbonImmutable $month): ?MonthPay
    {
        return MonthPay::query()->where('staff_id', $person->id)->where('month', $month->toDateString())->first();
    }

    private function paidHow(Request $request, Organization $gym): PaidHow
    {
        $request->validate([
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);

        return PaidHow::of(
            $gym,
            CarbonImmutable::parse($request->string('paid_on')->toString()),
            PaymentMethod::from($request->string('method')->toString()),
            $request->filled('reference') ? $request->string('reference')->toString() : null,
        );
    }

    private function monthIn(Request $request, Organization $gym): CarbonImmutable
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $thisMonth = $gym->today()->startOfMonth();
        $month = $request->filled('month') ? CarbonImmutable::parse($request->string('month')->toString().'-01') : $thisMonth;

        if ($month->greaterThan($thisMonth)) {
            throw PayRefused::monthNotStarted();
        }

        return $month;
    }

    /**
     * One figure of each person's pay, added up.
     *
     * @param  array<int, PaySheet>  $sheets
     * @param  callable(PaySheet): Money  $figure
     */
    private static function total(array $sheets, callable $figure): Money
    {
        return array_reduce($sheets, fn (Money $sum, PaySheet $sheet): Money => $sum->add($figure($sheet)), Money::zero());
    }
}
