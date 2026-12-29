<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\PlatformLog;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\PlatformBilling\Enums\GymBillReminder;
use App\Domains\PlatformBilling\Enums\GymPaymentMethod;
use App\Domains\PlatformBilling\Events\GymBillReminderDue;
use App\Domains\PlatformBilling\Events\GymInvoiceIssued;
use App\Domains\PlatformBilling\Events\GymInvoicePaid;
use App\Domains\PlatformBilling\Events\GymPausedForUnpaidBill;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * One invoice from the platform to a gym (ADR 0045), for a period of 1, 3, 6
 * or 12 months. It is issued 7 days before the period starts, is due on its
 * first day, and pauses the gym if still unpaid on its pause day. It keeps
 * the plan, branches and prices it was issued with, and who issued it (ADR
 * 0083); a wrong one is voided,
 * and the latest one voided is issued again on the next run.
 *
 * @property int $number
 * @property CarbonImmutable $period_starts_on
 * @property CarbonImmutable $period_ends_on
 * @property CarbonImmutable $issued_on
 * @property CarbonImmutable $due_on
 * @property CarbonImmutable $pauses_on
 * @property int|null $platform_plan_id
 * @property string $plan_name
 * @property int $branches
 * @property int $months
 * @property Money $monthly_price
 * @property Money $extra_branch_price
 * @property int $discount_percent
 * @property Money $total
 * @property Money $vat
 * @property string|null $tin
 * @property string $from_name the platform's name when it was issued, as the next three
 * @property string|null $from_tin
 * @property string|null $from_address
 * @property string|null $from_phone
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable|null $voided_at
 * @property CarbonImmutable|null $paused_gym_at
 * @property string|null $void_reason
 * @property-read User|null $voidedBy
 * @property-read PlatformPlan|null $plan
 */
class GymInvoice extends Model
{
    use BelongsToOrganization;

    /** How many days before its period an invoice is issued. */
    public const ISSUED_DAYS_AHEAD = 7;

    /** The most invoices one run issues for a gym, catching up after missed runs. */
    private const MOST_AT_ONCE = 12;

    protected static function booted(): void
    {
        self::saved(fn () => app(Packages::class)->forget());
    }

    /**
     * Issue every invoice that has come due to be issued for the gym: each
     * period's, 7 days before it starts. A period never starts in the past:
     * if its first day went by without an invoice (the gym was paused, or no
     * run happened), it starts today. Nothing is issued while the gym is paused.
     *
     * @return list<self> the invoices issued
     */
    public static function issueDue(Organization $gym): array
    {
        $issued = [];

        while (count($issued) < self::MOST_AT_ONCE && ($invoice = self::issueNext($gym)) !== null) {
            $issued[] = $invoice;
        }

        return $issued;
    }

    /**
     * Issue the gym's next invoice if it has come due to be issued.
     */
    public static function issueNext(Organization $gym): ?self
    {
        return DB::transaction(function () use ($gym): ?self {
            $subscription = GymSubscription::query()->acrossOrganizations()
                ->where('organization_id', $gym->getKey())
                ->lockForUpdate()
                ->first();
            $today = $gym->today();

            if ($subscription === null || $gym->refresh()->isSuspended()) {
                return null;
            }

            $startsOn = $subscription->next_period_starts_on->max($today);

            if ($today->lessThan($startsOn->subDays(self::ISSUED_DAYS_AHEAD))) {
                return null;
            }

            $branches = max(1, Branch::query()->acrossOrganizations()->where('organization_id', $gym->getKey())->count());
            $extras = $subscription->nextExtras();
            $charge = $subscription->charge($branches, $extras);
            $platform = PlatformDetails::current();
            $endsOn = $startsOn->addMonthsNoOverflow($subscription->months_per_invoice)->subDay();

            $invoice = new self;
            $invoice->forceFill([
                'organization_id' => $gym->getKey(),
                'number' => self::nextNumber(),
                'period_starts_on' => $startsOn,
                'period_ends_on' => $endsOn,
                'issued_on' => $today,
                'due_on' => $startsOn,
                'pauses_on' => $startsOn->addDays($subscription->grace_days),
                'platform_plan_id' => $subscription->platform_plan_id,
                'plan_name' => $subscription->plan->name,
                'branches' => $branches,
                'months' => $subscription->months_per_invoice,
                'monthly_price' => $charge->monthlyPrice,
                'extra_branch_price' => $charge->extraBranchPrice,
                'discount_percent' => $charge->discountPercent,
                'total' => $charge->total,
                'vat' => $charge->vat,
                'tin' => $subscription->tin,
                'from_name' => $platform->name,
                'from_tin' => $platform->tin,
                'from_address' => $platform->address,
                'from_phone' => $platform->phone,
            ])->save();

            foreach ($extras as $extra) {
                $extra->forceFill(['gym_invoice_id' => $invoice->getKey()])->save();
            }

            $subscription->forceFill(['next_period_starts_on' => $endsOn->addDay()])->save();

            GymInvoiceIssued::dispatch($invoice);

            return $invoice;
        });
    }

    /**
     * Void the invoice, saying why. When it is the gym's latest, its period
     * is issued again on the next run, with the gym's terms as they are then.
     *
     * @throws BillingRefused when it is paid or already voided
     */
    public function void(User $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw BillingRefused::noVoidReason();
        }

        DB::transaction(function () use ($by, $reason): void {
            $invoice = self::query()->acrossOrganizations()->lockForUpdate()->findOrFail($this->getKey());

            if ($invoice->voided_at !== null) {
                throw BillingRefused::alreadyVoided();
            }

            if ($invoice->paid_at !== null || GymInvoicePayment::query()->acrossOrganizations()->where('gym_invoice_id', $this->getKey())->exists()) {
                throw BillingRefused::paidInvoice();
            }

            $this->forceFill(['voided_at' => CarbonImmutable::now(), 'voided_by_user_id' => $by->getKey(), 'void_reason' => trim($reason)])->save();
            PlatformLog::record(PlatformAction::InvoiceVoided, $by, $this->organization, ['invoice' => $this->reference(), 'total' => $this->total, 'reason' => trim($reason)]);

            $subscription = GymSubscription::query()->acrossOrganizations()->where('organization_id', $this->organization_id)->lockForUpdate()->first();

            if ($subscription !== null && $subscription->next_period_starts_on->equalTo($this->period_ends_on->addDay())) {
                $subscription->forceFill(['next_period_starts_on' => $this->period_starts_on])->save();
            }
        });
    }

    /**
     * Record money the gym paid towards the invoice, from its receipt. The
     * invoice is paid once its payments reach the total.
     *
     * @throws BillingRefused when it is voided or paid, the amount is more than is owed, the transaction number is missing or already used, or the day is in the future
     */
    public function recordPayment(Money $amount, GymPaymentMethod $method, ?string $reference, CarbonImmutable $paidOn, User $by): GymInvoicePayment
    {
        $reference = $method->hasReference() ? strtoupper((string) preg_replace('/\s+/', '', (string) $reference)) : null;

        if ($method->hasReference() && $reference === '') {
            throw BillingRefused::referenceNeeded();
        }

        if (! $amount->isPositive()) {
            throw BillingRefused::nothingPaid();
        }

        return DB::transaction(function () use ($amount, $method, $reference, $paidOn, $by): GymInvoicePayment {
            $invoice = self::query()->acrossOrganizations()->lockForUpdate()->findOrFail($this->getKey());

            if ($invoice->voided_at !== null) {
                throw BillingRefused::alreadyVoided();
            }

            if ($invoice->paid_at !== null) {
                throw BillingRefused::alreadyPaid();
            }

            if ($amount->isGreaterThan($invoice->balance())) {
                throw BillingRefused::moreThanOwed($invoice->balance());
            }

            if ($paidOn->greaterThan(Organization::query()->findOrFail($this->organization_id)->today())) {
                throw BillingRefused::paidInTheFuture();
            }

            if ($reference !== null && GymInvoicePayment::query()->acrossOrganizations()->where('method', $method)->where('reference', $reference)->exists()) {
                throw BillingRefused::referenceUsed();
            }

            $payment = new GymInvoicePayment;
            $payment->forceFill([
                'organization_id' => $this->organization_id,
                'gym_invoice_id' => $this->getKey(),
                'amount' => $amount,
                'method' => $method,
                'reference' => $reference,
                'paid_on' => $paidOn,
                'recorded_by_user_id' => $by->getKey(),
            ])->save();
            PlatformLog::record(PlatformAction::InvoicePaymentRecorded, $by, $this->organization, [
                'invoice' => $this->reference(),
                'amount' => $amount,
                'method' => $method->label(),
                'reference' => $reference,
                'paid_on' => $paidOn,
            ]);

            if ($invoice->balance()->isZero()) {
                $this->forceFill(['paid_at' => CarbonImmutable::now()])->save();

                GymInvoicePaid::dispatch($this, $this->resumeGymIfSettled('Paid '.$this->reference()));
            }

            return $payment;
        });
    }

    /**
     * Pause the gym if one of its invoices is still unpaid on its pause day.
     * Each invoice pauses its gym once: a gym an admin resumed by hand isn't
     * paused again for the same invoice. A gym already paused stays as it is.
     *
     * @return self|null the invoice that paused the gym
     */
    public static function pauseGymIfUnpaid(Organization $gym): ?self
    {
        return DB::transaction(function () use ($gym): ?self {
            $invoice = self::query()->acrossOrganizations()->open()
                ->where('organization_id', $gym->getKey())
                ->whereNull('paused_gym_at')
                ->where('pauses_on', '<=', $gym->today()->toDateString())
                ->orderBy('due_on')
                ->lockForUpdate()
                ->first();

            if ($invoice === null || ! $gym->suspendForUnpaidBill('Unpaid invoice '.$invoice->reference().', due '.$invoice->due_on->format('j M Y').'.')) {
                return null;
            }

            $invoice->forceFill(['paused_gym_at' => CarbonImmutable::now()])->save();

            GymPausedForUnpaidBill::dispatch($invoice);

            return $invoice;
        });
    }

    /**
     * Announce the reminders of the gym's unpaid invoices that have come due:
     * on the due day (unless the invoice was issued that day, which told the
     * owners already), a week after it, and the day before the pause. Each
     * goes once; one whose day has passed is skipped.
     *
     * @return int how many reminders were announced
     */
    public static function remindOwnersOf(Organization $gym): int
    {
        $today = $gym->today();
        $reminded = 0;

        $invoices = self::query()->acrossOrganizations()->open()
            ->where('organization_id', $gym->getKey())
            ->where('due_on', '<=', $today->addDay()->toDateString())
            ->orderBy('due_on')
            ->get();

        foreach ($invoices as $invoice) {
            foreach (GymBillReminder::cases() as $reminder) {
                if ($invoice->getAttribute($reminder->sentColumn()) !== null || ! $invoice->isTimeFor($reminder, $today)) {
                    continue;
                }

                $claimed = self::query()->acrossOrganizations()
                    ->whereKey($invoice->getKey())
                    ->whereNull($reminder->sentColumn())
                    ->update([$reminder->sentColumn() => CarbonImmutable::now()]);

                if ($claimed === 1) {
                    GymBillReminderDue::dispatch($invoice, $reminder);
                    $reminded++;
                }
            }
        }

        return $reminded;
    }

    /**
     * Whether today is the day for this reminder of the invoice.
     */
    private function isTimeFor(GymBillReminder $reminder, CarbonImmutable $today): bool
    {
        $overdueOn = $this->due_on->addDays(GymBillReminder::OVERDUE_AFTER_DAYS);
        $warnOn = $this->pauses_on->subDay();

        return match ($reminder) {
            GymBillReminder::DueToday => $today->equalTo($this->due_on) && ! $this->issued_on->equalTo($this->due_on),
            GymBillReminder::Overdue => $today->equalTo($overdueOn) && $overdueOn->lessThan($warnOn),
            GymBillReminder::PausesTomorrow => $today->equalTo($warnOn) && $this->paused_gym_at === null && $warnOn->greaterThan($this->issued_on),
        };
    }

    /**
     * Give the gym more time to pay: the invoice pauses it on a later day.
     * A gym this invoice already paused reopens, if nothing else unpaid is
     * past its pause day.
     *
     * @throws BillingRefused when the invoice isn't open or the day is before its due day or not after today
     */
    public function moveGraceTo(CarbonImmutable $pausesOn, User $by): void
    {
        $gym = Organization::query()->findOrFail($this->organization_id);

        if (! $this->isOpen()) {
            throw BillingRefused::notOpen();
        }

        if (! $pausesOn->greaterThan($gym->today()) || $pausesOn->lessThan($this->due_on)) {
            throw BillingRefused::graceNotLater();
        }

        DB::transaction(function () use ($pausesOn, $by, $gym): void {
            PlatformLog::record(PlatformAction::InvoiceGivenTime, $by, $gym, ['invoice' => $this->reference(), 'until' => $pausesOn, 'until_was' => $this->pauses_on]);
            self::query()->acrossOrganizations()->whereKey($this->getKey())->update(['pauses_on' => $pausesOn->toDateString(), 'paused_gym_at' => null]);
            $this->refresh();
            $this->resumeGymIfSettled('Given until '.$pausesOn->format('j M Y').' to pay '.$this->reference(), $by);
        });
    }

    /**
     * Reopen the gym from a pause for an unpaid bill once none of its open
     * invoices is past its pause day.
     *
     * @return bool whether the gym reopened
     */
    private function resumeGymIfSettled(string $note, ?User $by = null): bool
    {
        $gym = Organization::query()->findOrFail($this->organization_id);
        $stillUnpaid = self::query()->acrossOrganizations()->open()
            ->where('organization_id', $gym->getKey())
            ->where('pauses_on', '<=', $gym->today()->toDateString())
            ->exists();

        return ! $stillUnpaid && $gym->resumeFromUnpaidBill($note, $by);
    }

    /**
     * What is still owed on the invoice.
     */
    public function balance(): Money
    {
        $paid = (int) GymInvoicePayment::query()->acrossOrganizations()->where('gym_invoice_id', $this->getKey())->sum('amount_minor');

        return $this->total->subtract(Money::ofMinor($paid, $this->total->currency));
    }

    /** @return HasMany<GymInvoicePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(GymInvoicePayment::class)->acrossOrganizations()->orderBy('paid_on')->orderBy('id');
    }

    /**
     * "INV-000123"
     */
    public function reference(): string
    {
        return sprintf('INV-%06d', $this->number);
    }

    public function isOpen(): bool
    {
        return $this->paid_at === null && $this->voided_at === null;
    }

    public function isOverdueOn(CarbonImmutable $today): bool
    {
        return $this->isOpen() && $today->greaterThan($this->due_on);
    }

    /**
     * Invoices still to be paid: neither paid nor voided.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereNull('paid_at')->whereNull('voided_at');
    }

    /**
     * The plan it was issued on; one from before ADR 0081 may have none.
     *
     * @return BelongsTo<PlatformPlan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(PlatformPlan::class, 'platform_plan_id');
    }

    /**
     * The extras it charges for (ADR 0083).
     *
     * @return HasMany<GymInvoiceExtra, $this>
     */
    public function extras(): HasMany
    {
        return $this->hasMany(GymInvoiceExtra::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_user_id');
    }

    /**
     * The next invoice number across the platform. Inside the issuing
     * transaction, so a rolled-back invoice gives its number back.
     */
    private static function nextNumber(): int
    {
        return (int) DB::scalar(
            "INSERT INTO platform_counters (name, last_number) VALUES ('gym_invoices', 1)
            ON CONFLICT (name) DO UPDATE SET last_number = platform_counters.last_number + 1
            RETURNING last_number",
            useReadPdo: false,
        );
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'period_starts_on' => 'immutable_date',
            'period_ends_on' => 'immutable_date',
            'issued_on' => 'immutable_date',
            'due_on' => 'immutable_date',
            'pauses_on' => 'immutable_date',
            'branches' => 'integer',
            'months' => 'integer',
            'monthly_price' => AsMoney::class.':monthly_price_minor,currency',
            'extra_branch_price' => AsMoney::class.':extra_branch_price_minor,currency',
            'discount_percent' => 'integer',
            'total' => AsMoney::class.':total_minor,currency',
            'vat' => AsMoney::class.':vat_minor,currency',
            'paid_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'paused_gym_at' => 'immutable_datetime',
            'due_reminder_sent_at' => 'immutable_datetime',
            'overdue_reminder_sent_at' => 'immutable_datetime',
            'pause_warning_sent_at' => 'immutable_datetime',
        ];
    }
}
