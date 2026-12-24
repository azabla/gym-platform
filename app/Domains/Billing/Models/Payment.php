<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Policies\PaymentPolicy;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Currency;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Money a member paid towards a membership or a training pack, or money given
 * back to them as a refund. The amount is always positive; the type says
 * which way it went. Every payment has its gym's next receipt number, and one
 * recorded by mistake is voided, never deleted. See ADR 0008 and ADR 0052.
 *
 * @property Money $amount The amount (amount_minor and currency).
 */
#[UseFactory(PaymentFactory::class)]
#[UsePolicy(PaymentPolicy::class)]
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * A payment names the member who paid, the member of what it pays for.
     */
    protected static function booted(): void
    {
        static::creating(function (self $payment): void {
            $payment->member_id ??= match (true) {
                $payment->membership_id !== null => Membership::query()->acrossOrganizations()->whereKey($payment->membership_id)->value('member_id'),
                $payment->training_pack_id !== null => TrainingPack::query()->acrossOrganizations()->whereKey($payment->training_pack_id)->value('member_id'),
                $payment->class_pass_id !== null => ClassPass::query()->acrossOrganizations()->whereKey($payment->class_pass_id)->value('member_id'),
                $payment->shop_sale_id !== null => ShopSale::query()->acrossOrganizations()->whereKey($payment->shop_sale_id)->value('member_id'),
                default => Invoice::query()->acrossOrganizations()->whereKey($payment->invoice_id)->value('member_id'),
            };
        });
    }

    /**
     * Record money the member paid towards the membership or training pack: by
     * the given method, at the branch, on the gym's date it was paid, received
     * by the staff member (nobody, for an online payment). What is paid for is
     * locked first, so two desks can't both take its last payment. See
     * refusalToReceive().
     */
    public static function receive(Membership|TrainingPack|ClassPass|Invoice|ShopSale $paidFor, Money $amount, PaymentMethod $method, ?string $reference, Branch $branch, CarbonImmutable $paidOn, ?Staff $receivedBy): self
    {
        return DB::transaction(function () use ($paidFor, $amount, $method, $reference, $branch, $paidOn, $receivedBy): self {
            $refusal = static::refusalToReceive(self::lock($paidFor), $amount);

            if ($refusal !== null) {
                throw $refusal;
            }

            return self::record(PaymentType::Payment, $paidFor, $amount, $method, $reference, $branch, $paidOn, $receivedBy);
        });
    }

    /**
     * Record money the member paid before their gym joined the platform, as
     * the gym's import brings it in: paid on the membership's first day, at
     * the branch, received by the staff member who ran the import. It counts
     * towards what the member owes, never as money taken (ADR 0044).
     */
    public static function bringIn(Membership $membership, Money $amount, Branch $branch, Staff $broughtInBy): self
    {
        return self::receive($membership, $amount, PaymentMethod::BroughtIn, null, $branch, $membership->starts_on, $broughtInBy);
    }

    /**
     * Give money back to the member for the cancelled membership or training
     * pack: by the given method, at the branch, on the gym's date it was given.
     * Locked first, like receive(). See refusalToRefund().
     */
    public static function refund(Membership|TrainingPack|ClassPass|Invoice $paidFor, Money $amount, PaymentMethod $method, ?string $reference, Branch $branch, CarbonImmutable $paidOn, Staff $refundedBy): self
    {
        return DB::transaction(function () use ($paidFor, $amount, $method, $reference, $branch, $paidOn, $refundedBy): self {
            $refusal = static::refusalToRefund(self::lock($paidFor), $amount);

            if ($refusal !== null) {
                throw $refusal;
            }

            return self::record(PaymentType::Refund, $paidFor, $amount, $method, $reference, $branch, $paidOn, $refundedBy);
        });
    }

    /**
     * Move money the member already paid from a membership to the one it was
     * changed to: out of the old one and into the new one, on the same day
     * (ADR 0078). No money changes hands, so it is never money taken, and the
     * change logs it. Called only by PlanChange::make(), which works out how
     * much.
     */
    public static function moveToTheNewPlan(Membership $from, Membership $to, Money $amount, Branch $branch, CarbonImmutable $movedOn, Staff $movedBy): void
    {
        DB::transaction(function () use ($from, $to, $amount, $branch, $movedOn, $movedBy): void {
            $refusal = static::refusalToRefund(self::lock($from), $amount) ?? static::refusalToReceive(self::lock($to), $amount);

            if ($refusal !== null) {
                throw $refusal;
            }

            self::record(PaymentType::Refund, $from, $amount, PaymentMethod::PlanChange, null, $branch, $movedOn, $movedBy);
            self::record(PaymentType::Payment, $to, $amount, PaymentMethod::PlanChange, null, $branch, $movedOn, $movedBy);
        });
    }

    /**
     * Why the member can't pay this amount towards the membership or training
     * pack, or null when they can: a cancelled one owes nothing more, and a
     * payment can't be more than the balance due.
     */
    public static function refusalToReceive(Membership|TrainingPack|ClassPass|Invoice|ShopSale $paidFor, Money $amount): ?PaymentRefused
    {
        if ($paidFor instanceof ShopSale && $paidFor->voided_at !== null) {
            return PaymentRefused::saleVoided();
        }

        if ($paidFor instanceof ShopSale && $paidFor->invoice_id !== null) {
            return PaymentRefused::payTheInvoice();
        }

        if (! $paidFor instanceof ShopSale && $paidFor->cancelled_at !== null) {
            return match (true) {
                $paidFor instanceof TrainingPack => PaymentRefused::trainingCancelled(),
                $paidFor instanceof ClassPass => PaymentRefused::classPassCancelled(),
                $paidFor instanceof Invoice => PaymentRefused::invoiceCancelled(),
                default => PaymentRefused::membershipCancelled(),
            };
        }

        $balanceDue = static::balanceOf($paidFor)->balanceDue;

        return $amount->isGreaterThan($balanceDue) ? PaymentRefused::moreThanBalanceDue($balanceDue) : null;
    }

    /**
     * Why this amount can't be refunded for the membership or training pack, or
     * null when it can: only a cancelled one is refunded, and never for more
     * than was paid towards it, or a membership changed to another plan, for
     * no more than the change left to give back (ADR 0078).
     */
    public static function refusalToRefund(Membership|TrainingPack|ClassPass|Invoice $paidFor, Money $amount): ?PaymentRefused
    {
        if ($paidFor instanceof Membership && $paidFor->changed_to_id !== null) {
            $leftToRefund = static::balanceOf($paidFor)->leftToRefund;

            return $amount->isGreaterThan($leftToRefund) ? PaymentRefused::moreThanLeftToRefund($leftToRefund) : null;
        }

        if ($paidFor->cancelled_at === null) {
            return match (true) {
                $paidFor instanceof TrainingPack => PaymentRefused::trainingNotCancelled(),
                $paidFor instanceof ClassPass => PaymentRefused::classPassNotCancelled(),
                $paidFor instanceof Invoice => PaymentRefused::invoiceNotCancelled(),
                default => PaymentRefused::membershipNotCancelled(),
            };
        }

        $amountPaid = static::balanceOf($paidFor)->amountPaid;

        return $amount->isGreaterThan($amountPaid) ? PaymentRefused::moreThanAmountPaid($amountPaid) : null;
    }

    /**
     * Where the membership or training pack stands with its money. See MembershipBalance.
     */
    public static function balanceOf(Membership|TrainingPack|ClassPass|Invoice|ShopSale $paidFor): MembershipBalance
    {
        return match (true) {
            $paidFor instanceof TrainingPack => static::balancesOfTraining([$paidFor])[$paidFor->id],
            $paidFor instanceof ClassPass => static::balancesOfClassPasses([$paidFor])[$paidFor->id],
            $paidFor instanceof Invoice => static::balancesOfInvoices([$paidFor])[$paidFor->id],
            $paidFor instanceof ShopSale => static::balancesOfShopSales([$paidFor])[$paidFor->id],
            default => static::balancesOf([$paidFor])[$paidFor->id],
        };
    }

    /**
     * Where each of the memberships stands with its money: one query for all of
     * them, keyed by membership id. Refunds count against what was paid, and
     * voided payments don't count at all.
     *
     * @param  array<int, Membership>  $memberships
     * @return array<int, MembershipBalance>
     */
    public static function balancesOf(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }

        $amountsPaidMinor = static::query()
            ->whereIn('membership_id', array_map(fn (Membership $membership): int => $membership->id, $memberships))
            ->counted()
            ->groupBy('membership_id')
            ->selectRaw('membership_id, SUM(CASE WHEN type = ? THEN -amount_minor ELSE amount_minor END) AS amount_paid_minor', [PaymentType::Refund->value])
            ->pluck('amount_paid_minor', 'membership_id');

        $balances = [];

        foreach ($memberships as $membership) {
            $balances[$membership->id] = MembershipBalance::of(
                $membership,
                Money::ofMinor((int) ($amountsPaidMinor[$membership->id] ?? 0), $membership->price->currency),
            );
        }

        return $balances;
    }

    /**
     * The ids of the memberships changed to another plan with money still to
     * give back (ADR 0078): paid, less what moved and was refunded, more than
     * the part used.
     *
     * @return Builder<Membership>
     */
    public static function membershipsWithCreditLeft(): Builder
    {
        return Membership::query()
            ->select('memberships.id')
            ->whereNotNull('memberships.changed_to_id')
            ->whereRaw(
                '(SELECT COALESCE(SUM(CASE WHEN payments.type = ? THEN -payments.amount_minor ELSE payments.amount_minor END), 0) FROM payments WHERE payments.membership_id = memberships.id AND payments.voided_at IS NULL) > memberships.price_minor - memberships.unused_minor',
                [PaymentType::Refund->value],
            );
    }

    /**
     * Where each of the training packs stands with its money, keyed by pack
     * id, as balancesOf() does for memberships.
     *
     * @param  array<int, TrainingPack>  $packs
     * @return array<int, MembershipBalance>
     */
    public static function balancesOfTraining(array $packs): array
    {
        if ($packs === []) {
            return [];
        }

        $amountsPaidMinor = static::query()
            ->whereIn('training_pack_id', array_map(fn (TrainingPack $pack): int => $pack->id, $packs))
            ->counted()
            ->groupBy('training_pack_id')
            ->selectRaw('training_pack_id, SUM(CASE WHEN type = ? THEN -amount_minor ELSE amount_minor END) AS amount_paid_minor', [PaymentType::Refund->value])
            ->pluck('amount_paid_minor', 'training_pack_id');

        $balances = [];

        foreach ($packs as $pack) {
            $balances[$pack->id] = MembershipBalance::of(
                $pack,
                Money::ofMinor((int) ($amountsPaidMinor[$pack->id] ?? 0), $pack->price->currency),
            );
        }

        return $balances;
    }

    /**
     * Where each of the class passes stands with its money, keyed by pass id,
     * as balancesOf() does for memberships (ADR 0057).
     *
     * @param  array<int, ClassPass>  $passes
     * @return array<int, MembershipBalance>
     */
    public static function balancesOfClassPasses(array $passes): array
    {
        if ($passes === []) {
            return [];
        }

        $amountsPaidMinor = static::query()
            ->whereIn('class_pass_id', array_map(fn (ClassPass $pass): int => $pass->id, $passes))
            ->counted()
            ->groupBy('class_pass_id')
            ->selectRaw('class_pass_id, SUM(CASE WHEN type = ? THEN -amount_minor ELSE amount_minor END) AS amount_paid_minor', [PaymentType::Refund->value])
            ->pluck('amount_paid_minor', 'class_pass_id');

        $balances = [];

        foreach ($passes as $pass) {
            $balances[$pass->id] = MembershipBalance::of(
                $pass,
                Money::ofMinor((int) ($amountsPaidMinor[$pass->id] ?? 0), $pass->price->currency),
            );
        }

        return $balances;
    }

    /**
     * Where each of the desk shop sales stands with its money, keyed by sale
     * id (ADR 0073): paid in full when sold, nothing due once voided.
     *
     * @param  array<int, ShopSale>  $sales
     * @return array<int, MembershipBalance>
     */
    public static function balancesOfShopSales(array $sales): array
    {
        if ($sales === []) {
            return [];
        }

        $amountsPaidMinor = static::query()
            ->whereIn('shop_sale_id', array_map(fn (ShopSale $sale): int => $sale->id, $sales))
            ->counted()
            ->groupBy('shop_sale_id')
            ->selectRaw('shop_sale_id, SUM(CASE WHEN type = ? THEN -amount_minor ELSE amount_minor END) AS amount_paid_minor', [PaymentType::Refund->value])
            ->pluck('amount_paid_minor', 'shop_sale_id');

        $balances = [];

        foreach ($sales as $sale) {
            $balances[$sale->id] = MembershipBalance::of($sale, Money::ofMinor((int) ($amountsPaidMinor[$sale->id] ?? 0), $sale->total->currency));
        }

        return $balances;
    }

    /**
     * Where each of the invoices stands with its money, keyed by invoice id,
     * as balancesOf() does for memberships (ADR 0071).
     *
     * @param  array<int, Invoice>  $invoices
     * @return array<int, MembershipBalance>
     */
    public static function balancesOfInvoices(array $invoices): array
    {
        if ($invoices === []) {
            return [];
        }

        $amountsPaidMinor = static::query()
            ->whereIn('invoice_id', array_map(fn (Invoice $invoice): int => $invoice->id, $invoices))
            ->counted()
            ->groupBy('invoice_id')
            ->selectRaw('invoice_id, SUM(CASE WHEN type = ? THEN -amount_minor ELSE amount_minor END) AS amount_paid_minor', [PaymentType::Refund->value])
            ->pluck('amount_paid_minor', 'invoice_id');

        $balances = [];

        foreach ($invoices as $invoice) {
            $balances[$invoice->id] = MembershipBalance::of(
                $invoice,
                Money::ofMinor((int) ($amountsPaidMinor[$invoice->id] ?? 0), $invoice->total->currency),
            );
        }

        return $balances;
    }

    /**
     * How much each of the members still owes across their memberships,
     * training, class passes and invoices, keyed by member id. Members owing nothing that counts are left out.
     *
     * @param  array<int, int>  $memberIds
     * @return array<int, Money>
     */
    public static function balancesDueOf(array $memberIds): array
    {
        $memberships = Membership::query()->whereIn('member_id', $memberIds)->notCancelled()->get();
        $balances = static::balancesOf($memberships->all());
        $balancesDue = [];

        foreach ($memberships as $membership) {
            $balanceDue = $balances[$membership->id]->balanceDue;

            $balancesDue[$membership->member_id] = isset($balancesDue[$membership->member_id])
                ? $balancesDue[$membership->member_id]->add($balanceDue)
                : $balanceDue;
        }

        $packs = TrainingPack::query()->whereIn('member_id', $memberIds)->notCancelled()->get();
        $packBalances = static::balancesOfTraining($packs->all());

        foreach ($packs as $pack) {
            $balanceDue = $packBalances[$pack->id]->balanceDue;

            $balancesDue[$pack->member_id] = isset($balancesDue[$pack->member_id])
                ? $balancesDue[$pack->member_id]->add($balanceDue)
                : $balanceDue;
        }

        $passes = ClassPass::query()->whereIn('member_id', $memberIds)->notCancelled()->get();
        $passBalances = static::balancesOfClassPasses($passes->all());

        foreach ($passes as $pass) {
            $balanceDue = $passBalances[$pass->id]->balanceDue;

            $balancesDue[$pass->member_id] = isset($balancesDue[$pass->member_id])
                ? $balancesDue[$pass->member_id]->add($balanceDue)
                : $balanceDue;
        }

        $invoices = Invoice::query()->whereIn('member_id', $memberIds)->notCancelled()->get();
        $invoiceBalances = static::balancesOfInvoices($invoices->all());

        foreach ($invoices as $invoice) {
            $balanceDue = $invoiceBalances[$invoice->id]->balanceDue;

            $balancesDue[$invoice->member_id] = isset($balancesDue[$invoice->member_id])
                ? $balancesDue[$invoice->member_id]->add($balanceDue)
                : $balanceDue;
        }

        return $balancesDue;
    }

    /**
     * What the payments the query finds add up to, leaving out voided ones:
     * the total received, the total refunded, the net, and the net for each
     * method. Every method that counts as money taken is listed, even with
     * nothing taken. Money brought in by an import is no money taken: it is
     * left out of all of these and totalled on its own (ADR 0044). Money moved
     * between plans is left out altogether (ADR 0078).
     *
     * @param  Builder<self>  $payments
     * @return array{received: Money, refunded: Money, net: Money, by_method: array<string, Money>, brought_in: Money}
     */
    public static function totalsOf(Builder $payments): array
    {
        $sums = (clone $payments)
            ->counted()
            ->groupBy('method', 'type', 'currency')
            ->selectRaw('method, type, currency, SUM(amount_minor) AS total_minor')
            ->toBase()
            ->get();

        $received = Money::zero();
        $refunded = Money::zero();
        $broughtIn = Money::zero();
        $netByMethod = [];

        foreach (PaymentMethod::moneyTaken() as $method) {
            $netByMethod[$method->value] = Money::zero();
        }

        foreach ($sums as $sum) {
            if ($sum->method === PaymentMethod::PlanChange->value) {
                continue;
            }

            $total = Money::ofMinor((int) $sum->total_minor, Currency::from($sum->currency));

            if ($sum->method === PaymentMethod::BroughtIn->value) {
                $broughtIn = $sum->type === PaymentType::Refund->value ? $broughtIn->subtract($total) : $broughtIn->add($total);

                continue;
            }

            if ($sum->type === PaymentType::Refund->value) {
                $refunded = $refunded->add($total);
                $netByMethod[$sum->method] = $netByMethod[$sum->method]->subtract($total);
            } else {
                $received = $received->add($total);
                $netByMethod[$sum->method] = $netByMethod[$sum->method]->add($total);
            }
        }

        return [
            'received' => $received,
            'refunded' => $refunded,
            'net' => $received->subtract($refunded),
            'by_method' => $netByMethod,
            'brought_in' => $broughtIn,
        ];
    }

    /**
     * The gym's next receipt number. The upsert locks the gym's counter until
     * the transaction ends, so two payments never get the same number, and a
     * payment that fails rolls its number back, so none is skipped. Call it
     * inside the transaction that saves the payment.
     */
    public static function nextReceiptNumber(int $organizationId): int
    {
        return (int) DB::scalar(
            'INSERT INTO receipt_counters (organization_id, last_number) VALUES (?, 1)
            ON CONFLICT (organization_id) DO UPDATE SET last_number = receipt_counters.last_number + 1
            RETURNING last_number',
            [$organizationId],
            useReadPdo: false,
        );
    }

    /**
     * A transaction number as it is stored: without spaces and in capitals, so
     * the same number can't be recorded twice by typing it differently.
     */
    public static function tidyReference(string $reference): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $reference));
    }

    /**
     * The payment that counts and already has this transaction number for the
     * method, if any: the same transfer can't be recorded twice.
     */
    public static function recordedWithReference(PaymentMethod $method, string $reference): ?self
    {
        return static::query()->counted()->where('method', $method)->where('reference', static::tidyReference($reference))->first();
    }

    /** The shortest time between two texts of the same receipt, in seconds (ADR 0050). */
    public const RECEIPT_TEXT_EVERY_SECONDS = 60;

    /**
     * Whether its receipt can be texted to the member now: a payment, not
     * voided, moved between plans or texted in the last minute.
     */
    public function canTextReceipt(): bool
    {
        return $this->type === PaymentType::Payment
            && $this->member_id !== null
            && $this->method !== PaymentMethod::PlanChange
            && $this->voided_at === null
            && ($this->receipt_texted_at === null || $this->receipt_texted_at->addSeconds(self::RECEIPT_TEXT_EVERY_SECONDS)->isPast());
    }

    /**
     * Note that the receipt was texted to the member now.
     */
    public function markReceiptTexted(): void
    {
        $this->forceFill(['receipt_texted_at' => CarbonImmutable::now()])->save();
    }

    /**
     * Void the payment or refund, because it was recorded by mistake. It stays
     * on record, with who voided it and why, but no longer counts. Its
     * membership or training pack is locked first, like receive(). See refusalToVoid().
     */
    public function void(Staff $voidedBy, string $reason): void
    {
        DB::transaction(function () use ($voidedBy, $reason): void {
            self::lock($this->paidFor());
            $refusal = $this->refresh()->refusalToVoid();

            if ($refusal !== null) {
                throw $refusal;
            }

            $this->voided_at = CarbonImmutable::now();
            $this->voidedBy()->associate($voidedBy);
            $this->void_reason = $reason;
            $this->save();

            Activity::record(ActivityAction::PaymentVoided, $this, $voidedBy, $this->branch_id, [
                'receipt' => $this->receipt_number,
                'amount' => $this->amount,
                'type' => $this->type->value,
                'reason' => $reason,
            ]);
        });
    }

    /**
     * Why the payment can't be voided, or null when it can: it mustn't be
     * voided already, and voiding a payment mustn't leave more refunded than
     * paid towards what it paid for. Void the refund first.
     */
    public function refusalToVoid(): ?PaymentRefused
    {
        if ($this->voided_at !== null) {
            return PaymentRefused::alreadyVoided();
        }

        // A sale's payment is voided with the sale, so its stock goes back (ADR 0073).
        if ($this->shop_sale_id !== null && $this->shopSale?->voided_at === null) {
            return PaymentRefused::voidTheSale();
        }

        // Money moved between plans stays moved: change the plan again instead (ADR 0078).
        if ($this->method === PaymentMethod::PlanChange) {
            return PaymentRefused::movedBetweenPlans();
        }

        if ($this->type === PaymentType::Payment && $this->amount->isGreaterThan(static::balanceOf($this->paidFor())->amountPaid)) {
            return $this->membership?->changed_to_id === null
                ? PaymentRefused::voidLeavesMoreRefundedThanPaid()
                : PaymentRefused::movedToTheNewPlan();
        }

        return null;
    }

    /**
     * The membership paid for, if it paid for one.
     *
     * @return BelongsTo<Membership, $this>
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /**
     * The training pack paid for, if it paid for one (ADR 0052).
     *
     * @return BelongsTo<TrainingPack, $this>
     */
    public function trainingPack(): BelongsTo
    {
        return $this->belongsTo(TrainingPack::class);
    }

    /**
     * The class pass paid for, if it paid for one (ADR 0057).
     *
     * @return BelongsTo<ClassPass, $this>
     */
    public function classPass(): BelongsTo
    {
        return $this->belongsTo(ClassPass::class);
    }

    /**
     * The invoice paid, if it paid one (ADR 0071).
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * The desk shop sale paid, if it paid one (ADR 0073).
     *
     * @return BelongsTo<ShopSale, $this>
     */
    public function shopSale(): BelongsTo
    {
        return $this->belongsTo(ShopSale::class);
    }

    /**
     * What the payment was for: a membership, a training pack, a class pass,
     * an invoice or a desk shop sale, exactly one.
     */
    public function paidFor(): Membership|TrainingPack|ClassPass|Invoice|ShopSale
    {
        $paidFor = $this->membership ?? $this->trainingPack ?? $this->classPass ?? $this->invoice ?? $this->shopSale;

        if ($paidFor === null) {
            throw new LogicException("Payment {$this->id} pays for nothing.");
        }

        return $paidFor;
    }

    /**
     * The name of what it paid for, as receipts show it: the plan's, or the
     * training package's, the class pass's, or the invoice's number.
     */
    public function paidForName(): string
    {
        $paidFor = $this->paidFor();

        return match (true) {
            $paidFor instanceof TrainingPack => (string) $paidFor->package?->name,
            $paidFor instanceof ClassPass => $paidFor->typeName(),
            $paidFor instanceof Invoice => __('Invoice :invoice', ['invoice' => $paidFor->label()]),
            $paidFor instanceof ShopSale => __('Sale :sale', ['sale' => $paidFor->label()]),
            default => (string) $paidFor->plan?->name,
        };
    }

    /**
     * The member who paid, even if they have been archived since.
     *
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /**
     * The branch where the money was taken.
     *
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'received_by_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'voided_by_staff_id')->withTrashed();
    }

    /**
     * Payments that count: not voided.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function counted(Builder $query): void
    {
        $query->whereNull('voided_at');
    }

    /**
     * Payments that count as money taken: not voided, and not money brought
     * in by an import, which was paid before the gym joined (ADR 0044), or
     * moved from another plan, which was counted when it was paid (ADR 0078).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function moneyTaken(Builder $query): void
    {
        $query->whereNull('voided_at')->whereNotIn('method', PaymentMethod::notMoneyTaken());
    }

    /**
     * Payments and refunds taken at any of the branches; every one when the
     * branches are null (every branch). See ADR 0025.
     *
     * @param  Builder<self>  $query
     * @param  list<int>|null  $branchIds
     */
    #[Scope]
    protected function takenAtAnyOf(Builder $query, ?array $branchIds): void
    {
        if ($branchIds !== null) {
            $query->whereIn('branch_id', $branchIds);
        }
    }

    /**
     * The membership or training pack as it is now, locked until the transaction ends.
     */
    private static function lock(Membership|TrainingPack|ClassPass|Invoice|ShopSale $paidFor): Membership|TrainingPack|ClassPass|Invoice|ShopSale
    {
        return $paidFor::query()->whereKey($paidFor->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Save the payment or refund with the gym's next receipt number. A typed
     * transaction number is tidied; an online provider's reference is kept
     * exactly as it was given.
     */
    private static function record(PaymentType $type, Membership|TrainingPack|ClassPass|Invoice|ShopSale $paidFor, Money $amount, PaymentMethod $method, ?string $reference, Branch $branch, CarbonImmutable $paidOn, ?Staff $receivedBy): self
    {
        $payment = new self;
        $payment->organization()->associate($paidFor->organization_id);
        $payment->receipt_number = static::nextReceiptNumber($paidFor->organization_id);
        $payment->type = $type;
        match (true) {
            $paidFor instanceof TrainingPack => $payment->trainingPack()->associate($paidFor),
            $paidFor instanceof ClassPass => $payment->classPass()->associate($paidFor),
            $paidFor instanceof Invoice => $payment->invoice()->associate($paidFor),
            $paidFor instanceof ShopSale => $payment->shopSale()->associate($paidFor),
            default => $payment->membership()->associate($paidFor),
        };
        $payment->member_id = $paidFor->member_id;
        $payment->amount = $amount;
        $payment->method = $method;
        $payment->reference = $reference === null || $method->isOnline() ? $reference : static::tidyReference($reference);
        $payment->paid_on = $paidOn;
        $payment->branch()->associate($branch);
        $payment->receivedBy()->associate($receivedBy);
        $payment->save();

        // The change of plan logs the money it moves, on one line (ADR 0078).
        if ($method === PaymentMethod::PlanChange) {
            PaymentRecorded::dispatch($payment);

            return $payment;
        }

        // Who took or gave back money, flagged when it is dated before today (ADR 0046).
        $backdated = $paidOn->lessThan(Organization::query()->findOrFail($paidFor->organization_id)->today());
        Activity::record(
            $type === PaymentType::Refund ? ActivityAction::PaymentRefunded : ActivityAction::PaymentReceived,
            $payment,
            $receivedBy,
            $branch->id,
            [
                'receipt' => $payment->receipt_number,
                'amount' => $amount,
                'method' => $method->value,
                'reference' => $payment->reference,
                'paid_on' => $paidOn,
                'backdated' => $backdated,
            ],
            flagged: $backdated && ! $method->isBroughtIn(),
        );

        PaymentRecorded::dispatch($payment);

        return $payment;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'receipt_number' => 'integer',
            'type' => PaymentType::class,
            'amount' => AsMoney::class.':amount_minor,currency',
            'method' => PaymentMethod::class,
            'paid_on' => 'immutable_date',
            'voided_at' => 'immutable_datetime',
            'receipt_texted_at' => 'immutable_datetime',
        ];
    }
}
