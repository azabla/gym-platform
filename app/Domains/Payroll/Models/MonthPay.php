<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\StaffPayExpense;
use App\Domains\Billing\Models\Expense;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Events\PaySentForApproval;
use App\Domains\Payroll\Events\StaffPaid;
use App\Domains\Payroll\Events\StaffPaymentUndone;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\PaidHow;
use App\Domains\Payroll\Policies\PayPolicy;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Payroll\Sheets\SheetLine;
use App\Domains\Payroll\Sheets\Suggestion;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * One person's pay for one month (ADR 0080). Until an owner approves it, only
 * what people decided and typed is kept, and PaySheets works out the rest;
 * approving fixes every line. What changes in the month afterwards is
 * suggested in the next one. Paying it records one expense, once.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $staff_id
 * @property CarbonImmutable $month
 * @property CarbonImmutable|null $sent_at
 * @property int|null $sent_by_staff_id
 * @property CarbonImmutable|null $approved_at
 * @property int|null $approved_by_staff_id
 * @property bool $agreed_in_writing
 * @property PayBasis|null $basis
 * @property Money|null $rate
 * @property array<string, int>|null $facts
 * @property CarbonImmutable|null $paid_at
 * @property int|null $paid_by_staff_id
 * @property CarbonImmutable|null $paid_on
 * @property PaymentMethod|null $paid_method
 * @property string|null $paid_reference
 * @property int|null $expense_id
 * @property-read Staff $staff
 * @property-read Collection<int, MonthPayLine> $lines
 */
#[UsePolicy(PayPolicy::class)]
class MonthPay extends Model
{
    use BelongsToOrganization;

    public function status(): MonthPayStatus
    {
        return match (true) {
            $this->paid_at !== null => MonthPayStatus::Paid,
            $this->approved_at !== null => MonthPayStatus::Approved,
            $this->sent_at !== null => MonthPayStatus::Waiting,
            default => MonthPayStatus::Preparing,
        };
    }

    /**
     * The people paid here in the month, by name: those whose pay is set, and
     * who hadn't left before it. An accountant of some branches gets only
     * those whose branches are all theirs.
     *
     * @return Collection<int, Staff>
     */
    public static function people(Organization $gym, CarbonImmutable $month, Staff $reader): Collection
    {
        return self::staffIn($gym, $month, $reader)
            ->whereIn('id', array_keys(PayTerms::inMonth($month)))
            ->get();
    }

    /**
     * The staff working here in the month whose pay isn't set, by name.
     *
     * @return Collection<int, Staff>
     */
    public static function withoutPaySet(Organization $gym, CarbonImmutable $month, Staff $reader): Collection
    {
        return self::staffIn($gym, $month, $reader)
            ->whereNull('deleted_at')
            ->whereNotIn('id', PayTerms::query()->where('month', '<=', $month->startOfMonth()->toDateString())->select('staff_id'))
            ->get();
    }

    /**
     * Count the suggested amount, another one, or nothing.
     *
     * @param  Money  $amount  above zero, whichever way the suggestion goes; zero to leave it out
     *
     * @throws PayRefused
     */
    public static function decide(Staff $person, CarbonImmutable $month, PayLineKind $kind, Money $amount, Staff $by, ?string $note = null): void
    {
        if ($amount->isNegative()) {
            throw PayRefused::amountNotAboveZero();
        }

        DB::transaction(function () use ($person, $month, $kind, $amount, $by, $note): void {
            $pay = self::opened($person, $month);
            $suggestion = $pay->sheet()->suggestionOf($kind) ?? throw PayRefused::nothingSuggested();
            $left = SalaryAdvance::leftOf([$person->id])[$person->id];

            if ($kind === PayLineKind::Advance && $amount->isGreaterThan($left)) {
                throw PayRefused::moreThanTheAdvance($left->format());
            }

            $pay->keepDecision($kind, $suggestion->amount, $suggestion->amount->isNegative() ? $amount->negate() : $amount, $suggestion->details, $by, $note);
        });
    }

    /**
     * Count every suggestion nobody decided yet, as suggested.
     *
     * @return int how many there were
     */
    public static function acceptAll(Staff $person, CarbonImmutable $month, Staff $by): int
    {
        return DB::transaction(function () use ($person, $month, $by): int {
            $pay = self::opened($person, $month);
            $undecided = $pay->sheet()->undecided();

            foreach ($undecided as $suggestion) {
                $pay->keepDecision($suggestion->kind, $suggestion->amount, $suggestion->amount, $suggestion->details, $by, null);
            }

            return count($undecided);
        });
    }

    /**
     * Add an amount to the month, or take one off, for a reason: a bonus, or
     * a uniform. An addition is taxed unless told otherwise.
     *
     * @throws PayRefused
     */
    public static function addLine(Staff $person, CarbonImmutable $month, PayLineKind $kind, Money $amount, string $reason, bool $isTaxed, Staff $by): MonthPayLine
    {
        if (! $kind->isTyped() || ! $amount->isPositive()) {
            throw PayRefused::amountNotAboveZero();
        }

        if (trim($reason) === '') {
            throw PayRefused::noReason();
        }

        return DB::transaction(function () use ($person, $month, $kind, $amount, $reason, $isTaxed, $by): MonthPayLine {
            return self::opened($person, $month)->keep(new SheetLine(
                $kind,
                $kind === PayLineKind::Deduction ? $amount->negate() : $amount,
                isTaxed: $kind === PayLineKind::Addition && $isTaxed,
                note: trim($reason),
            ), $by);
        });
    }

    /**
     * Take away an amount typed by mistake.
     *
     * @throws PayRefused once the month is approved
     */
    public static function removeLine(MonthPayLine $line): void
    {
        DB::transaction(function () use ($line): void {
            $pay = self::query()->findOrFail($line->month_pay_id);
            self::opened($pay->staff()->firstOrFail(), $pay->month)->lines()->whereKey($line->id)->whereIn('kind', [PayLineKind::Addition, PayLineKind::Deduction])->delete();
        });
    }

    /**
     * Tell the owners the month is ready for them to approve.
     *
     * @throws PayRefused
     */
    public static function send(Staff $person, CarbonImmutable $month, Staff $by): self
    {
        return DB::transaction(function () use ($person, $month, $by): self {
            $pay = self::opened($person, $month);

            if ($pay->sent_at === null) {
                $othersWaiting = self::query()->where('month', $pay->month->toDateString())->whereNotNull('sent_at')->whereNull('approved_at')->exists();
                $pay->forceFill(['sent_at' => CarbonImmutable::now(), 'sent_by_staff_id' => $by->id])->save();
                PaySentForApproval::dispatch($pay, $othersWaiting, $by);
            }

            return $pay;
        });
    }

    /**
     * Approve what the month comes to, which fixes it. The amount is the one
     * the owner saw: when a session or a time changed it since, they look
     * again first.
     *
     * @param  bool  $agreedInWriting  the person agreed in writing to more than a third being taken off
     *
     * @throws PayRefused
     */
    public static function approve(Staff $person, CarbonImmutable $month, Money $seen, bool $agreedInWriting, Staff $by): self
    {
        return DB::transaction(function () use ($person, $month, $seen, $agreedInWriting, $by): self {
            $pay = self::opened($person, $month);
            $sheet = $pay->sheet();
            $refusal = self::refusalToApprove($sheet, $agreedInWriting) ?? ($sheet->net()->equals($seen) ? null : PayRefused::changedSinceSeen($sheet->net()->format()));

            if ($refusal !== null) {
                throw $refusal;
            }

            // Decisions whose facts changed since no longer count.
            $standing = array_filter($sheet->suggestions, fn (Suggestion $suggestion): bool => ! $suggestion->isUndecided());
            $pay->lines()->whereIn('kind', PayLineKind::suggested())
                ->whereNotIn('kind', array_map(fn (Suggestion $suggestion): PayLineKind => $suggestion->kind, $standing))
                ->delete();

            foreach ($sheet->lines as $line) {
                if ($line->id === null) {
                    $pay->keep($line, null);
                }
            }

            $pay->forceFill([
                'approved_at' => CarbonImmutable::now(),
                'approved_by_staff_id' => $by->id,
                'agreed_in_writing' => $agreedInWriting && $sheet->takesOffMoreThanAThird(),
                'basis' => $sheet->basis,
                'rate_minor' => $sheet->rate?->minor,
                'currency' => $sheet->rate?->currency->value,
                'facts' => $sheet->facts->toArray(),
            ])->save();

            Activity::record(ActivityAction::PayApproved, $pay, $by, null, [
                'person' => $person->user->name,
                'month' => $month,
                'net' => $sheet->net(),
                'earned' => $sheet->earned(),
                'taken_off' => $sheet->takenOff(),
            ], flagged: $sheet->takesOffMoreThanAThird());

            return $pay;
        });
    }

    /**
     * Why pay that comes to this can't be approved, or null when it can.
     */
    public static function refusalToApprove(PaySheet $sheet, bool $agreedInWriting): ?PayRefused
    {
        return match (true) {
            $sheet->earned()->isZero() && $sheet->takenOff()->isZero() => PayRefused::nothingToPay(),
            $sheet->net()->isNegative() => PayRefused::takesOffMoreThanThePay(),
            $sheet->takesOffMoreThanAThird() && ! $agreedInWriting => PayRefused::needsTheirWrittenWord(),
            default => null,
        };
    }

    /**
     * Mark approved pay as paid out, which records it as an expense of the
     * whole gym. Pay an advance took all of has nothing to pay out, and no
     * expense.
     *
     * @param  BankFile|null  $through  the file it was sent in, given only by BankFile::markPaid()
     *
     * @throws PayRefused when it isn't approved, was paid already or waits in a bank file
     */
    public function markPaid(PaidHow $how, Staff $by, ?BankFile $through = null): void
    {
        DB::transaction(function () use ($how, $by, $through): void {
            $pay = self::lock($this);

            if ($pay->approved_at === null) {
                throw PayRefused::notApprovedYet();
            }

            if ($pay->paid_at !== null) {
                throw PayRefused::alreadyPaid();
            }

            $pay->refuseInABankFile($through);
            $net = $pay->sheet()->net();
            $pay->forceFill([
                'paid_at' => CarbonImmutable::now(),
                'paid_by_staff_id' => $by->id,
                'paid_on' => $how->on,
                'paid_method' => $how->method,
                'paid_reference' => $how->reference,
                'expense_id' => $net->isPositive() ? Expense::recordStaffPay($by, StaffPayExpense::Pay, $pay->month, $net, $how->on, $how->method, $how->reference)->id : null,
            ])->save();

            Activity::record(ActivityAction::PayPaid, $pay, $by, null, [
                'person' => $pay->staff->user->name,
                'month' => $pay->month,
                'net' => $net,
                'method' => $how->method->value,
                'paid_on' => $how->on,
            ]);
            StaffPaid::dispatch($pay, $by);
        });

        $this->refresh();
    }

    /**
     * Undo pay marked paid by mistake: its expense is voided, and it is
     * approved and waiting to be paid again.
     *
     * @throws PayRefused
     */
    public function undoPayment(Staff $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw PayRefused::noReason();
        }

        DB::transaction(function () use ($by, $reason): void {
            $pay = self::lock($this);

            if ($pay->paid_at === null) {
                throw PayRefused::notPaidYet();
            }

            if ($pay->expense_id !== null) {
                Expense::query()->findOrFail($pay->expense_id)->voidStaffPay($by, $reason);
            }

            Activity::record(ActivityAction::PayPaymentUndone, $pay, $by, null, [
                'person' => $pay->staff->user->name,
                'month' => $pay->month,
                'net' => $pay->sheet()->net(),
                'reason' => trim($reason),
            ]);

            // It may go in another bank file, when it was paid by one.
            BankFileLine::query()->held()->where('month_pay_id', $pay->id)->update(['released_at' => CarbonImmutable::now()]);
            $pay->forceFill(['paid_at' => null, 'paid_by_staff_id' => null, 'paid_on' => null, 'paid_method' => null, 'paid_reference' => null, 'expense_id' => null])->save();
            StaffPaymentUndone::dispatch($pay, $by);
        });

        $this->refresh();
    }

    /**
     * Send the month back to be prepared again, approved or not: its amounts
     * are worked out afresh, and what was decided and typed stays.
     *
     * @throws PayRefused
     */
    public function sendBack(Staff $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw PayRefused::noReason();
        }

        DB::transaction(function () use ($by, $reason): void {
            $pay = self::lock($this);

            if ($pay->paid_at !== null) {
                throw PayRefused::alreadyPaid();
            }

            if ($pay->approved_at === null && $pay->sent_at === null) {
                throw PayRefused::notSentYet();
            }

            $pay->refuseInABankFile();

            if ($pay->approved_at !== null) {
                Activity::record(ActivityAction::PaySentBack, $pay, $by, null, [
                    'person' => $pay->staff->user->name,
                    'month' => $pay->month,
                    'net' => $pay->sheet()->net(),
                    'reason' => trim($reason),
                ]);
            }

            $pay->lines()->whereNull('by_staff_id')->delete();
            $pay->forceFill([
                'sent_at' => null,
                'sent_by_staff_id' => null,
                'approved_at' => null,
                'approved_by_staff_id' => null,
                'agreed_in_writing' => false,
                'basis' => null,
                'rate_minor' => null,
                'currency' => null,
                'facts' => null,
            ])->save();
        });

        $this->refresh();
    }

    /**
     * What it comes to now.
     */
    public function sheet(): PaySheet
    {
        return $this->approved_at === null
            ? app(PaySheets::class)->for($this->staff, $this->month, CarbonImmutable::now()) ?? throw PayRefused::notPaidHere()
            : PaySheets::fixed($this);
    }

    /**
     * Whether any month of the person's from the first up to, but not
     * including, the second is approved.
     */
    public static function anyApproved(int $staffId, CarbonImmutable $from, ?CarbonImmutable $before): bool
    {
        return self::query()
            ->where('staff_id', $staffId)
            ->whereNotNull('approved_at')
            ->where('month', '>=', $from->toDateString())
            ->when($before !== null, fn (Builder $query) => $query->where('month', '<', $before?->toDateString()))
            ->exists();
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /** @return HasMany<MonthPayLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(MonthPayLine::class)->orderBy('id');
    }

    /** @return BelongsTo<Staff, $this> */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'sent_by_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'approved_by_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'paid_by_staff_id')->withTrashed();
    }

    /**
     * The person's month, locked to change it, made when nothing was decided
     * about it yet.
     *
     * @throws PayRefused when it can't change
     */
    private static function opened(Staff $person, CarbonImmutable $month): self
    {
        $gym = Organization::query()->findOrFail($person->organization_id);
        $month = $month->startOfMonth();

        // One change at a time for a person, with what they are paid.
        Staff::query()->withTrashed()->whereKey($person->id)->lockForUpdate()->first();

        if ($month->greaterThan($gym->today())) {
            throw PayRefused::monthNotStarted();
        }

        // Once the gym's platform plan no longer includes staff pay, only the months that began while it did are finished (ADR 0081).
        $lastDay = app(Packages::class)->lastDayOf(Feature::StaffPay, $gym);

        if ($lastDay !== null && $month->greaterThan($lastDay)) {
            throw PayRefused::notInPackage();
        }

        $pay = self::query()->where('staff_id', $person->id)->where('month', $month->toDateString())->first();

        if ($pay?->approved_at !== null) {
            throw PayRefused::alreadyApproved();
        }

        if (! isset(PayTerms::inMonth($month, [$person->id])[$person->id])) {
            throw PayRefused::notPaidHere();
        }

        if ($pay === null) {
            $pay = new self;
            $pay->forceFill(['organization_id' => $person->organization_id, 'staff_id' => $person->id, 'month' => $month])->save();
        }

        return $pay;
    }

    /**
     * Pay in a bank file is paid with the file, so nobody is paid twice
     * (ADR 0086).
     *
     * @throws PayRefused
     */
    private function refuseInABankFile(?BankFile $exceptThis = null): void
    {
        $holding = BankFileLine::query()->held()->where('month_pay_id', $this->id)->first();

        if ($holding !== null && $holding->bank_file_id !== $exceptThis?->id) {
            throw PayRefused::inABankFile();
        }
    }

    private static function lock(self $pay): self
    {
        Staff::query()->withTrashed()->whereKey($pay->staff_id)->lockForUpdate()->first();

        return self::query()->findOrFail($pay->id);
    }

    /**
     * @param  array<string, int|string>  $details
     */
    private function keepDecision(PayLineKind $kind, Money $suggested, Money $amount, array $details, Staff $by, ?string $note): void
    {
        $this->lines()->where('kind', $kind)->delete();
        $this->keep(new SheetLine($kind, $amount, $details, note: $note === null || trim($note) === '' ? null : trim($note)), $by, $suggested);
    }

    private function keep(SheetLine $line, ?Staff $by, ?Money $suggested = null): MonthPayLine
    {
        $kept = new MonthPayLine;
        $kept->forceFill([
            'organization_id' => $this->organization_id,
            'month_pay_id' => $this->id,
            'kind' => $line->kind,
            'amount' => $line->amount,
            'suggested_minor' => $suggested?->minor,
            'is_taxed' => $line->isTaxed,
            'details' => $line->details,
            'note' => $line->note,
            'by_staff_id' => $by?->id,
        ])->save();

        return $kept;
    }

    /**
     * Everyone who works here in the month, or did until some day of it, paid
     * or not, by name: those whose pay the reader sees.
     *
     * @return Builder<Staff>
     */
    public static function staffIn(Organization $gym, CarbonImmutable $month, Staff $reader): Builder
    {
        $branchIds = $reader->limitedToBranchIds();
        $firstMoment = CarbonImmutable::parse($month->startOfMonth()->toDateString(), $gym->timezone)->utc();

        return Staff::query()->withTrashed()->with('user')
            ->where(fn (Builder $query) => $query->whereNull('deleted_at')->orWhere('deleted_at', '>=', $firstMoment))
            ->when($branchIds !== null, fn (Builder $query) => $query
                ->where('works_at_all_branches', false)
                ->whereDoesntHave('branches', fn (Builder $branches) => $branches->whereKeyNot($branchIds)))
            ->orderBy(User::query()->select('name')->whereColumn('users.id', 'staff.user_id'));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'staff_id' => 'integer',
            'month' => 'immutable_date',
            'sent_at' => 'immutable_datetime',
            'sent_by_staff_id' => 'integer',
            'approved_at' => 'immutable_datetime',
            'approved_by_staff_id' => 'integer',
            'agreed_in_writing' => 'boolean',
            'basis' => PayBasis::class,
            'rate' => AsMoney::class.':rate_minor,currency',
            'facts' => 'array',
            'paid_at' => 'immutable_datetime',
            'paid_by_staff_id' => 'integer',
            'paid_on' => 'immutable_date',
            'paid_method' => PaymentMethod::class,
            'expense_id' => 'integer',
        ];
    }
}
