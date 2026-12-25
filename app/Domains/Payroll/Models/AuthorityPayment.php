<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Enums\StaffPayExpense;
use App\Domains\Billing\Models\Expense;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\PaidHow;
use App\Domains\Payroll\Policies\PayPolicy;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * The income tax or the pension of a month paid over to the tax office or the
 * pension fund (ADR 0080), for everyone whose pay was approved by then. Pay
 * approved afterwards leaves more to pay over.
 *
 * @property int $id
 * @property int $organization_id
 * @property StaffPayExpense $kind
 * @property CarbonImmutable $month
 * @property Money $amount
 * @property int $recorded_by_staff_id
 * @property int $expense_id
 * @property CarbonImmutable|null $undone_at
 * @property-read Expense $expense
 */
#[UsePolicy(PayPolicy::class)]
class AuthorityPayment extends Model
{
    use BelongsToOrganization;

    /**
     * What the month's approved pay owes the authorities, and what of it is
     * still to be paid over.
     *
     * @return array{income_tax: array{owed: Money, left: Money}, pension: array{owed: Money, left: Money}}
     */
    public static function standingsOf(CarbonImmutable $month): array
    {
        $month = $month->startOfMonth()->toDateString();
        $owed = [StaffPayExpense::IncomeTax->value => 0, StaffPayExpense::Pension->value => 0];
        $lines = MonthPayLine::query()
            ->whereIn('month_pay_id', MonthPay::query()->where('month', $month)->whereNotNull('approved_at')->select('id'))
            ->whereIn('kind', [PayLineKind::IncomeTax, PayLineKind::Pension])
            ->get();

        foreach ($lines as $line) {
            $owed[$line->kind->value] += -$line->amount->minor + (int) ($line->details['gym_minor'] ?? 0);
        }

        $paid = self::query()->where('month', $month)->whereNull('undone_at')->toBase()->selectRaw('kind, SUM(amount_minor) AS paid_minor')->groupBy('kind')->pluck('paid_minor', 'kind');
        $standing = fn (StaffPayExpense $kind): array => [
            'owed' => Money::ofMinor($owed[$kind->value]),
            'left' => Money::ofMinor(max(0, $owed[$kind->value] - (int) ($paid[$kind->value] ?? 0))),
        ];

        return ['income_tax' => $standing(StaffPayExpense::IncomeTax), 'pension' => $standing(StaffPayExpense::Pension)];
    }

    /**
     * Record that what is left of the month's tax or pension was paid over.
     *
     * @param  StaffPayExpense  $kind  the income tax or the pension
     *
     * @throws PayRefused when nothing is left
     */
    public static function record(Organization $gym, StaffPayExpense $kind, CarbonImmutable $month, PaidHow $how, Staff $by): self
    {
        return DB::transaction(function () use ($gym, $kind, $month, $how, $by): self {
            // One at a time for a gym, so the same tax isn't recorded twice.
            Organization::query()->whereKey($gym->id)->lockForUpdate()->first();

            $left = match ($kind) {
                StaffPayExpense::IncomeTax => self::standingsOf($month)['income_tax']['left'],
                StaffPayExpense::Pension => self::standingsOf($month)['pension']['left'],
                default => Money::zero(),
            };

            if ($left->isZero()) {
                throw PayRefused::nothingLeftToPayOver();
            }

            $payment = new self;
            $payment->forceFill([
                'organization_id' => $gym->id,
                'kind' => $kind,
                'month' => $month->startOfMonth(),
                'amount' => $left,
                'recorded_by_staff_id' => $by->id,
                'expense_id' => Expense::recordStaffPay($by, $kind, $month->startOfMonth(), $left, $how->on, $how->method, $how->reference)->id,
            ])->save();

            Activity::record(ActivityAction::PayTaxPaid, $payment, $by, null, [
                'kind' => $kind->value,
                'month' => $month->startOfMonth(),
                'amount' => $left,
                'method' => $how->method->value,
                'paid_on' => $how->on,
            ]);

            return $payment;
        });
    }

    /**
     * Undo one recorded by mistake: its expense is voided.
     *
     * @throws PayRefused
     */
    public function undo(Staff $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw PayRefused::noReason();
        }

        DB::transaction(function () use ($by, $reason): void {
            if (self::query()->lockForUpdate()->findOrFail($this->id)->undone_at !== null) {
                throw PayRefused::alreadyUndone();
            }

            $this->forceFill(['undone_at' => CarbonImmutable::now(), 'undone_by_staff_id' => $by->id])->save();
            $this->expense->voidStaffPay($by, $reason);

            Activity::record(ActivityAction::PayTaxUndone, $this, $by, null, [
                'kind' => $this->kind->value,
                'month' => $this->month,
                'amount' => $this->amount,
                'reason' => trim($reason),
            ]);
        });
    }

    /** @return BelongsTo<Expense, $this> */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => StaffPayExpense::class,
            'month' => 'immutable_date',
            'amount' => AsMoney::class.':amount_minor,currency',
            'recorded_by_staff_id' => 'integer',
            'expense_id' => 'integer',
            'undone_at' => 'immutable_datetime',
        ];
    }
}
