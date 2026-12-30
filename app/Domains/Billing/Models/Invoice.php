<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Billing\Events\InvoiceRaised;
use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Policies\InvoicePolicy;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Money a member owes the gym for anything besides a plan, training or a
 * class pass (ADR 0071), such as a locker for a month or a lost key: one or
 * more lines, numbered per gym (INV-1, INV-2, …), with an optional due date.
 * Payments pay towards it as towards a membership (ADR 0008); what is owed
 * is worked out from them. It is cancelled, with a reason, only while
 * nothing is paid on it.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $number
 * @property int $member_id
 * @property int $branch_id
 * @property int|null $issued_by_staff_id null when it was raised by itself (ADR 0087)
 * @property CarbonImmutable $issued_on
 * @property CarbonImmutable|null $due_on
 * @property Money $total
 * @property string|null $note
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancel_reason
 * @property-read Member $member
 * @property-read Branch $branch
 */
#[UseFactory(InvoiceFactory::class)]
#[UsePolicy(InvoicePolicy::class)]
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use BelongsToOrganization, HasFactory;

    public const MOST_QUANTITY = 99;

    /**
     * Raise an invoice to the member at the branch, with its lines: each a
     * description, a quantity (1–99) and a price each, and optionally the
     * charge it was picked from. The member is told. A fee is raised by
     * nobody (ADR 0087).
     *
     * @param  list<array{description: string, quantity: int, unit_price: Money, charge_id?: int|null}>  $lines
     *
     * @throws InvoiceRefused
     */
    public static function raise(?Staff $by, Member $member, Branch $branch, array $lines, ?CarbonImmutable $dueOn = null, ?string $note = null, ?RepeatingInvoice $repeat = null): self
    {
        $today = Organization::query()->findOrFail($member->organization_id)->today();

        $refusal = match (true) {
            $member->trashed() => InvoiceRefused::memberArchived(),
            $by !== null && ! $by->worksAt($branch) => InvoiceRefused::notTheirBranch(),
            $lines === [] => InvoiceRefused::noLines(),
            $dueOn !== null && $dueOn->lt($today) => InvoiceRefused::dueBeforeIssued(),
            default => self::refusalOfLines($lines),
        };

        if ($refusal !== null) {
            throw $refusal;
        }

        $total = array_reduce($lines, fn (Money $sum, array $line): Money => $sum->add($line['unit_price']->multiply($line['quantity'])), Money::zero());

        return DB::transaction(function () use ($by, $member, $branch, $lines, $dueOn, $note, $today, $total, $repeat): self {
            $invoice = new self;
            $invoice->forceFill([
                'organization_id' => $member->organization_id,
                'number' => self::nextNumber($member->organization_id),
                'member_id' => $member->getKey(),
                'repeating_invoice_id' => $repeat?->getKey(),
                'branch_id' => $branch->getKey(),
                'issued_by_staff_id' => $by?->getKey(),
                'issued_on' => $today->toDateString(),
                'due_on' => $dueOn?->toDateString(),
                'total' => $total,
                'note' => blank($note) ? null : trim((string) $note),
            ])->save();

            foreach ($lines as $line) {
                $saved = new InvoiceLine;
                $saved->forceFill([
                    'organization_id' => $member->organization_id,
                    'invoice_id' => $invoice->getKey(),
                    'charge_id' => $line['charge_id'] ?? null,
                    'description' => trim($line['description']),
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'amount' => $line['unit_price']->multiply($line['quantity']),
                ])->save();
            }

            Activity::record(ActivityAction::InvoiceRaised, $invoice, $by, $branch->getKey(), [
                'invoice' => $invoice->label(),
                'member' => $member->full_name,
                'total' => $total,
                'lines' => count($lines),
                'repeating' => $repeat !== null,
            ]);

            InvoiceRaised::dispatch($invoice);

            return $invoice;
        });
    }

    /**
     * Cancel it, raised by mistake, while nothing is paid on it. Its open
     * payment link is cancelled too; if the member still pays it on Chapa's
     * page, the link then needs a refund. A fee that turns out not to be
     * owed is cancelled by nobody (ADR 0087).
     *
     * @throws InvoiceRefused
     */
    public function cancel(?Staff $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw InvoiceRefused::noReason();
        }

        DB::transaction(function () use ($by, $reason): void {
            $invoice = self::query()->lockForUpdate()->findOrFail($this->getKey());

            if ($invoice->cancelled_at !== null) {
                throw InvoiceRefused::alreadyCancelled();
            }

            if (Payment::query()->where('invoice_id', $this->getKey())->whereNull('voided_at')->exists()) {
                throw InvoiceRefused::somethingPaid();
            }

            $sale = ShopSale::query()->where('invoice_id', $this->getKey())->whereNull('voided_at')->first();

            if ($sale !== null) {
                throw InvoiceRefused::voidTheSale($sale->label());
            }

            $this->forceFill(['cancelled_at' => CarbonImmutable::now(), 'cancelled_by_staff_id' => $by?->getKey(), 'cancel_reason' => trim($reason)])->save();

            PaymentLink::query()->whereBelongsTo($this)->pending()->get()->each(fn (PaymentLink $link) => $link->cancel($by));

            Activity::record(ActivityAction::InvoiceCancelled, $this, $by, $this->branch_id, [
                'invoice' => $this->label(),
                'total' => $this->total,
                'reason' => trim($reason),
            ]);
        });
    }

    /**
     * "INV-7", as receipts and messages name it.
     */
    public function label(): string
    {
        return 'INV-'.$this->number;
    }

    /**
     * Invoices not cancelled.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notCancelled(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    /**
     * Where it stands, given its balance (Payment::balanceOf()).
     */
    public function statusWith(MembershipBalance $balance): InvoiceStatus
    {
        return match (true) {
            $this->cancelled_at !== null => InvoiceStatus::Cancelled,
            ! $balance->balanceDue->isPositive() => InvoiceStatus::Paid,
            $balance->amountPaid->isPositive() => InvoiceStatus::PartPaid,
            default => InvoiceStatus::Open,
        };
    }

    /**
     * Whether something is still owed on it after its due date.
     */
    public function isOverdueWith(MembershipBalance $balance, CarbonImmutable $today): bool
    {
        return $this->due_on !== null && $this->due_on->lt($today) && $this->statusWith($balance)->isOwing();
    }

    /**
     * Invoices the staff member may see: those raised at their branches.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $query->atBranches($staff->limitedToBranchIds());
    }

    /**
     * Invoices with the status, as statusWith() works it out, in SQL.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withStatus(Builder $query, InvoiceStatus $status): void
    {
        $paid = self::paidSql();
        $bindings = [PaymentType::Refund->value];

        match ($status) {
            InvoiceStatus::Cancelled => $query->whereNotNull('cancelled_at'),
            InvoiceStatus::Paid => $query->whereNull('cancelled_at')->whereRaw("{$paid} >= invoices.total_minor", $bindings),
            InvoiceStatus::PartPaid => $query->whereNull('cancelled_at')->whereRaw("{$paid} > 0", $bindings)->whereRaw("{$paid} < invoices.total_minor", $bindings),
            InvoiceStatus::Open => $query->whereNull('cancelled_at')->whereRaw("{$paid} <= 0", $bindings),
        };
    }

    /**
     * Invoices with something still owed after their due date.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function overdueOn(Builder $query, CarbonImmutable $today): void
    {
        $query->whereNull('cancelled_at')
            ->where('due_on', '<', $today->toDateString())
            ->whereRaw(self::paidSql().' < invoices.total_minor', [PaymentType::Refund->value]);
    }

    /**
     * Invoices of members at the branches, or every one when null.
     *
     * @param  Builder<self>  $query
     * @param  list<int>|null  $branchIds
     */
    #[Scope]
    protected function atBranches(Builder $query, ?array $branchIds): void
    {
        if ($branchIds !== null) {
            $query->whereIn('branch_id', $branchIds);
        }
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'issued_by_staff_id')->withTrashed();
    }

    /**
     * The payments taken on it, voided ones too.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * The repeating invoice that raised it, if one did (ADR 0072).
     *
     * @return BelongsTo<RepeatingInvoice, $this>
     */
    public function repeatingInvoice(): BelongsTo
    {
        return $this->belongsTo(RepeatingInvoice::class);
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('id');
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
            'issued_on' => 'immutable_date',
            'due_on' => 'immutable_date',
            'total' => AsMoney::class.':total_minor,currency',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /**
     * Why the lines can't be invoiced, or null when they can: each needs a
     * description, a quantity from 1 to 99 and a price.
     *
     * @param  list<array{description: string, quantity: int, unit_price: Money, charge_id?: int|null}>  $lines
     */
    public static function refusalOfLines(array $lines): ?InvoiceRefused
    {
        foreach ($lines as $line) {
            $refusal = match (true) {
                trim($line['description']) === '' => InvoiceRefused::lineWithoutDescription(),
                $line['quantity'] < 1 || $line['quantity'] > self::MOST_QUANTITY => InvoiceRefused::lineQuantity(),
                ! $line['unit_price']->isPositive() => InvoiceRefused::lineWithoutPrice(),
                default => null,
            };

            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * What is paid on the invoice after refunds, in minor units; it takes
     * the refund type as its one binding.
     */
    private static function paidSql(): string
    {
        return '(SELECT COALESCE(SUM(CASE WHEN payments.type = ? THEN -payments.amount_minor ELSE payments.amount_minor END), 0) FROM payments WHERE payments.invoice_id = invoices.id AND payments.voided_at IS NULL)';
    }

    /**
     * The gym's next invoice number, taken inside the transaction that
     * saves the invoice, as receipt numbers are (ADR 0008).
     */
    private static function nextNumber(int $organizationId): int
    {
        return (int) DB::scalar(
            'INSERT INTO invoice_counters (organization_id, last_number) VALUES (?, 1)
            ON CONFLICT (organization_id) DO UPDATE SET last_number = invoice_counters.last_number + 1
            RETURNING last_number',
            [$organizationId],
            useReadPdo: false,
        );
    }
}
