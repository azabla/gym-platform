<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Chapa\ChapaClient;
use App\Domains\Billing\Chapa\ChapaTransaction;
use App\Domains\Billing\Chapa\Exceptions\ChapaRequestFailed;
use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Events\PaymentLinkNeedsRefund;
use App\Domains\Billing\Events\PaymentLinkSentToMember;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Policies\PaymentLinkPolicy;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Pricing\PriceChoice;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Discount\SalePrice;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use Carbon\CarbonImmutable;
use Database\Factories\PaymentLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A link to Chapa's payment page for an amount owed on a membership or
 * training, or to buy a plan or training package in the app. Staff share it
 * with the member, who pays with any method the gym's own Chapa account
 * accepts; once Chapa confirms the payment, it is recorded like any other. A
 * membership or training has at most one pending link. See ADR 0009 and
 * ADR 0053.
 *
 * @property Money $amount The amount asked for (amount_minor and currency).
 * @property Money|null $list_amount The plan's price when a link to buy it with a promo code was opened.
 */
#[UseFactory(PaymentLinkFactory::class)]
#[UsePolicy(PaymentLinkPolicy::class)]
class PaymentLink extends Model
{
    /** @use HasFactory<PaymentLinkFactory> */
    use BelongsToOrganization, HasFactory;

    /** A link isn't texted to the member again within this many minutes. */
    public const MINUTES_BETWEEN_TEXTS = 10;

    /**
     * Ask Chapa, with the gym's own account, for a payment page for the amount
     * owed on the membership, and keep the link to it. Staff create links, and
     * so do members in their app (no staff member then). Chapa calls the
     * callback URL once the member has paid. Nothing is saved when Chapa
     * refuses or doesn't answer.
     */
    public static function open(Membership $membership, Money $amount, Branch $branch, ?Staff $createdBy, ChapaAccount $chapaAccount, string $callbackUrl): self
    {
        $link = new self;
        $link->organization()->associate($membership->organization_id);
        $link->member()->associate($membership->member_id);
        $link->membership()->associate($membership);
        $link->branch()->associate($branch);
        $link->createdBy()->associate($createdBy);
        $link->amount = $amount;
        $link->tx_ref = 'GP-'.Str::ulid();
        $link->status = PaymentLinkStatus::Pending;
        $link->checkout_url = app(ChapaClient::class)->startCheckout($link, $chapaAccount->secret_key, $callbackUrl);
        $link->save();

        return $link;
    }

    /**
     * Why staff can't open a link for the amount on the membership, or null
     * when they can: the gym must have connected Chapa, the membership must
     * not have an open link already, and it must still be owed the amount.
     * The API and the staff panel both ask (ADR 0029).
     */
    public static function refusalToOpen(Membership $membership, Money $amount): ?PaymentRefused
    {
        if (! ChapaAccount::takesNewPayments()) {
            return PaymentRefused::noChapaAccount();
        }

        if (static::query()->whereBelongsTo($membership)->pending()->exists()) {
            return PaymentRefused::linkAlreadyOpen();
        }

        return Payment::refusalToReceive($membership, $amount)
            ?? ($amount->isPositive() ? null : PaymentRefused::nothingDue());
    }

    /**
     * Ask Chapa for a payment page for the amount owed on a member's training
     * (ADR 0053), as open() does for a membership: by staff, or by the member
     * in their app (no staff member then).
     */
    public static function openForTraining(TrainingPack $pack, Money $amount, Branch $branch, ?Staff $createdBy, ChapaAccount $chapaAccount, string $callbackUrl): self
    {
        $link = new self;
        $link->organization()->associate($pack->organization_id);
        $link->member()->associate($pack->member_id);
        $link->trainingPack()->associate($pack);
        $link->branch()->associate($branch);
        $link->createdBy()->associate($createdBy);
        $link->amount = $amount;
        $link->tx_ref = 'GP-'.Str::ulid();
        $link->status = PaymentLinkStatus::Pending;
        $link->checkout_url = app(ChapaClient::class)->startCheckout($link, $chapaAccount->secret_key, $callbackUrl);
        $link->save();

        return $link;
    }

    /**
     * Why a link can't be opened for the amount on the training, or null when
     * it can, as refusalToOpen() says for a membership.
     */
    public static function refusalToOpenForTraining(TrainingPack $pack, Money $amount): ?PaymentRefused
    {
        if (! ChapaAccount::takesNewPayments()) {
            return PaymentRefused::noChapaAccount();
        }

        if (static::query()->whereBelongsTo($pack)->whereNull('training_package_id')->pending()->exists()) {
            return PaymentRefused::trainingLinkAlreadyOpen();
        }

        return Payment::refusalToReceive($pack, $amount)
            ?? ($amount->isPositive() ? null : PaymentRefused::nothingDueOnTraining());
    }

    /**
     * Ask Chapa for a payment page for the member to buy the training package
     * in their app (ADR 0053), at its price, with the trainer and branch they
     * chose. The training is created only once Chapa confirms the payment
     * (see settle()), starting that day.
     */
    /**
     * Ask Chapa for a payment page for the amount owed on the class pass
     * (ADR 0057), as openForTraining() does for training.
     */
    public static function openForClassPass(ClassPass $pass, Money $amount, Branch $branch, ?Staff $createdBy, ChapaAccount $chapaAccount, string $callbackUrl): self
    {
        $link = new self;
        $link->organization()->associate($pass->organization_id);
        $link->member()->associate($pass->member_id);
        $link->classPass()->associate($pass);
        $link->branch()->associate($branch);
        $link->createdBy()->associate($createdBy);
        $link->amount = $amount;
        $link->tx_ref = 'GP-'.Str::ulid();
        $link->status = PaymentLinkStatus::Pending;
        $link->checkout_url = app(ChapaClient::class)->startCheckout($link, $chapaAccount->secret_key, $callbackUrl);
        $link->save();

        return $link;
    }

    /**
     * Why a link for this amount can't be opened on the class pass, or null
     * when it can, as refusalToOpenForTraining() does for training.
     */
    public static function refusalToOpenForClassPass(ClassPass $pass, Money $amount): ?PaymentRefused
    {
        if (! ChapaAccount::takesNewPayments()) {
            return PaymentRefused::noChapaAccount();
        }

        if (static::query()->whereBelongsTo($pass)->whereNull('class_pass_type_id')->pending()->exists()) {
            return PaymentRefused::classPassLinkAlreadyOpen();
        }

        return Payment::refusalToReceive($pass, $amount)
            ?? ($amount->isPositive() ? null : PaymentRefused::nothingDueOnClassPass());
    }

    /**
     * Ask Chapa for a payment page for the amount owed on the invoice
     * (ADR 0071), as openForClassPass() does for a class pass: by staff, or
     * by the member in their app (no staff member then).
     */
    public static function openForInvoice(Invoice $invoice, Money $amount, Branch $branch, ?Staff $createdBy, ChapaAccount $chapaAccount, string $callbackUrl): self
    {
        $link = new self;
        $link->organization()->associate($invoice->organization_id);
        $link->member()->associate($invoice->member_id);
        $link->invoice()->associate($invoice);
        $link->branch()->associate($branch);
        $link->createdBy()->associate($createdBy);
        $link->amount = $amount;
        $link->tx_ref = 'GP-'.Str::ulid();
        $link->status = PaymentLinkStatus::Pending;
        $link->checkout_url = app(ChapaClient::class)->startCheckout($link, $chapaAccount->secret_key, $callbackUrl);
        $link->save();

        return $link;
    }

    /**
     * Why a link for this amount can't be opened on the invoice, or null
     * when it can, as refusalToOpenForClassPass() does for a class pass.
     */
    public static function refusalToOpenForInvoice(Invoice $invoice, Money $amount): ?PaymentRefused
    {
        if (! ChapaAccount::takesNewPayments()) {
            return PaymentRefused::noChapaAccount();
        }

        if (static::query()->whereBelongsTo($invoice)->pending()->exists()) {
            return PaymentRefused::invoiceLinkAlreadyOpen();
        }

        return Payment::refusalToReceive($invoice, $amount)
            ?? ($amount->isPositive() ? null : PaymentRefused::nothingDueOnInvoice());
    }

    /**
     * Ask Chapa for a payment page to buy the class pass type at the branch
     * (ADR 0057), at its price. The pass is created once Chapa confirms the
     * payment, from that day.
     */
    public static function openToBuyClassPass(Member $member, ClassPassType $passType, Branch $branch, ChapaAccount $chapaAccount, string $callbackUrl, ?PriceChoice $priceChoice = null): self
    {
        $link = new self;
        $link->organization()->associate($member->organization_id);
        $link->member()->associate($member);
        $link->classPassType()->associate($passType);
        $link->branch()->associate($branch);
        $link->amount = $passType->price;
        $link->priceWith($priceChoice);
        $link->tx_ref = 'GP-'.Str::ulid();
        $link->status = PaymentLinkStatus::Pending;
        $link->checkout_url = app(ChapaClient::class)->startCheckout($link, $chapaAccount->secret_key, $callbackUrl);
        $link->save();

        return $link;
    }

    public static function openToBuyTraining(Member $member, TrainingPackage $package, Staff $trainer, Branch $branch, ChapaAccount $chapaAccount, string $callbackUrl, ?PriceChoice $priceChoice = null): self
    {
        $link = new self;
        $link->organization()->associate($member->organization_id);
        $link->member()->associate($member);
        $link->trainingPackage()->associate($package);
        $link->trainer()->associate($trainer);
        $link->branch()->associate($branch);
        $link->amount = $package->price;
        $link->priceWith($priceChoice);
        $link->tx_ref = 'GP-'.Str::ulid();
        $link->status = PaymentLinkStatus::Pending;
        $link->checkout_url = app(ChapaClient::class)->startCheckout($link, $chapaAccount->secret_key, $callbackUrl);
        $link->save();

        return $link;
    }

    /**
     * Ask Chapa for a payment page for the member to buy the plan in their
     * app, at its price now, and keep the link to it. The membership is
     * created only once Chapa confirms the payment (see settle()), so an
     * abandoned checkout leaves nothing behind. At a lower price, through a
     * promo code or the member's discount group, the link is for that price,
     * names what gave it, and keeps the plan's price as its list amount (ADR
     * 0013, ADR 0030 and ADR 0032).
     */
    public static function openForPlan(Member $member, Plan $plan, Branch $branch, ChapaAccount $chapaAccount, string $callbackUrl, ?PriceChoice $priceChoice = null): self
    {
        $link = new self;
        $link->organization()->associate($member->organization_id);
        $link->member()->associate($member);
        $link->plan()->associate($plan);
        $link->branch()->associate($branch);
        $link->amount = $priceChoice === null ? $plan->price : $priceChoice->price;

        if ($priceChoice?->isDiscounted() === true) {
            $link->promoCode()->associate($priceChoice->promoCode);
            $link->discountGroup()->associate($priceChoice->discountGroup);
            $link->list_amount = $priceChoice->listPrice;
        }

        $link->tx_ref = 'GP-'.Str::ulid();
        $link->status = PaymentLinkStatus::Pending;
        $link->checkout_url = app(ChapaClient::class)->startCheckout($link, $chapaAccount->secret_key, $callbackUrl);
        $link->save();

        return $link;
    }

    /**
     * Sell the link's plan to its member, now that they have paid for it,
     * starting after their last membership. Nothing is sold to a member who
     * left the gym meanwhile.
     */
    private function buyThePlan(): ?Membership
    {
        $member = $this->member;
        $plan = $this->plan;

        if ($plan === null || $member->trashed()) {
            return null;
        }

        $membership = Membership::buyInApp(
            $member,
            $plan,
            Membership::firstFreeDayFor($member, $this->organization->today()),
            $this->amount,
            $this->promoCode,
            $this->list_amount,
            $this->discountGroup,
        );
        $this->membership()->associate($membership);

        return $membership;
    }

    /**
     * Sell the link's training package to its member, now that they have paid
     * for it, from the gym's today, with the trainer and branch they chose.
     * Null when it can't be sold any more (see TrainingPack::buyInApp()).
     */
    private function buyTheTraining(): ?TrainingPack
    {
        $package = $this->trainingPackage;
        $trainer = $this->trainer;

        if ($package === null || $trainer === null) {
            return null;
        }

        $pack = TrainingPack::buyInApp($this->member, $package, $trainer, $this->branch, $this->organization->today(), $this->salePrice());
        $this->trainingPack()->associate($pack);

        return $pack;
    }

    /**
     * Sell the link's class pass type to its member, now that they have paid
     * for it, from the gym's today, at the branch they chose (ADR 0057).
     * Null when the member has left; the money is then refunded.
     */
    private function buyTheClassPass(): ?ClassPass
    {
        $passType = $this->classPassType;

        if ($passType === null) {
            return null;
        }

        $pass = ClassPass::buyInApp($this->member, $passType, $this->branch, $this->salePrice());
        $this->classPass()->associate($pass);

        return $pass;
    }

    /**
     * Charge a discount group's or promo code's price, keeping the list price
     * and where the discount came from, so what it buys records them once
     * paid (ADR 0032, 0058).
     */
    private function priceWith(?PriceChoice $priceChoice): void
    {
        if ($priceChoice?->isDiscounted() !== true) {
            return;
        }

        $this->amount = $priceChoice->price;
        $this->list_amount = $priceChoice->listPrice;
        $this->promoCode()->associate($priceChoice->promoCode);
        $this->discountGroup()->associate($priceChoice->discountGroup);
    }

    /**
     * What training or a class pass bought through the link is sold for: the
     * amount paid, below the list price with the code or group (ADR 0058).
     */
    private function salePrice(): SalePrice
    {
        $listPrice = $this->list_amount ?? $this->amount;
        $reason = $this->promoCode?->discountReason() ?? $this->discountGroup?->discountReason();

        return new SalePrice($listPrice, $this->amount, $reason, $this->promo_code_id, $this->discount_group_id);
    }

    /**
     * Whether the link is for buying a class pass, rather than paying what is owed on one.
     */
    public function isToBuyClassPass(): bool
    {
        return $this->class_pass_type_id !== null;
    }

    /**
     * Whether the link pays for a class pass, bought or owed (ADR 0057).
     */
    public function isForClassPass(): bool
    {
        return $this->class_pass_id !== null || $this->class_pass_type_id !== null;
    }

    /**
     * Whether the link is for buying training, rather than paying what is owed on it.
     */
    public function isToBuyTraining(): bool
    {
        return $this->training_package_id !== null;
    }

    /**
     * Whether the link pays for training, bought or owed (ADR 0053).
     */
    public function isForTraining(): bool
    {
        return $this->training_pack_id !== null || $this->training_package_id !== null;
    }

    /**
     * What the link pays for, as Chapa's page says: "Monthly membership" or
     * "10 sessions training".
     */
    public function description(): string
    {
        return match (true) {
            $this->invoice_id !== null => $this->planName(),
            $this->isForTraining() => "{$this->planName()} training",
            $this->isForClassPass() => "{$this->planName()} class pass",
            default => "{$this->planName()} membership",
        };
    }

    /**
     * Whether the link is for buying a plan, rather than paying a membership.
     */
    public function isForAPlan(): bool
    {
        return $this->plan_id !== null;
    }

    /**
     * The name of the plan or training package the link pays for.
     */
    public function planName(): string
    {
        if ($this->invoice_id !== null) {
            return 'Invoice '.$this->invoice?->label();
        }

        if ($this->isForClassPass()) {
            $passType = $this->classPassType ?? $this->classPass?->passType;

            return $passType === null ? 'Classes' : $passType->name;
        }

        if ($this->isForTraining()) {
            $package = $this->trainingPackage ?? $this->trainingPack?->package;

            return $package === null ? 'Training' : $package->name;
        }

        $plan = $this->plan_id === null ? $this->membership?->plan : $this->plan;

        return $plan === null ? 'Membership' : $plan->name;
    }

    /**
     * The member chose another plan, or another amount to pay (ADR 0077), so
     * their unpaid link is cancelled, by them rather than by staff. If they
     * already paid it on Chapa's page, it still counts when Chapa confirms it.
     */
    public function cancelForAnotherPlan(): void
    {
        $this->status = PaymentLinkStatus::Cancelled;
        $this->cancelled_at = CarbonImmutable::now();
        $this->save();
    }

    /**
     * Cancel the open link, for example because the member paid another way.
     * If the member still pays on Chapa's page, the payment is recorded when
     * the membership still owes it (see settle()).
     */
    public function cancel(?Staff $cancelledBy): void
    {
        DB::transaction(function () use ($cancelledBy): void {
            $this->status = PaymentLinkStatus::Cancelled;
            $this->cancelled_at = CarbonImmutable::now();
            $this->forceFill(['cancelled_by_staff_id' => $cancelledBy?->id])->save();

            Activity::record(ActivityAction::PaymentLinkCancelled, $this, $cancelledBy, $this->branch_id, ['amount' => $this->amount]);
        });
    }

    /**
     * Why the link can't be marked refunded, or null when it can: only a link
     * needing a refund can be (ADR 0031).
     */
    public function refusalToMarkRefunded(): ?PaymentRefused
    {
        return $this->status === PaymentLinkStatus::RefundNeeded ? null : PaymentRefused::noRefundNeeded();
    }

    /**
     * The gym gave the member's money back from its Chapa dashboard. The link
     * is locked meanwhile, so two desks marking it at once refund it once.
     *
     * @throws PaymentRefused when the link doesn't need a refund
     */
    public function markRefunded(Staff $refundedBy, ?string $note): void
    {
        DB::transaction(function () use ($refundedBy, $note): void {
            $paymentLink = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $refusal = $paymentLink->refusalToMarkRefunded();

            if ($refusal !== null) {
                throw $refusal;
            }

            $paymentLink->status = PaymentLinkStatus::Refunded;
            $paymentLink->refunded_at = CarbonImmutable::now();
            $paymentLink->refundedBy()->associate($refundedBy);
            $paymentLink->refund_note = $note === null || trim($note) === '' ? null : trim($note);
            $paymentLink->save();

            Activity::record(ActivityAction::PaymentLinkRefunded, $paymentLink, $refundedBy, $paymentLink->branch_id, [
                'amount' => $paymentLink->amount,
                'note' => $paymentLink->refund_note,
            ]);
        });

        $this->refresh();
    }

    /**
     * Why the link can't be texted to the member now, or null when it can: it
     * must be open, and not texted in the last few minutes (ADR 0031).
     */
    public function refusalToSendBySms(CarbonImmutable $now): ?PaymentRefused
    {
        if ($this->status !== PaymentLinkStatus::Pending) {
            return PaymentRefused::linkNotOpen();
        }

        if ($this->sms_sent_at !== null && $this->sms_sent_at->greaterThan($now->subMinutes(self::MINUTES_BETWEEN_TEXTS))) {
            return PaymentRefused::textedAMomentAgo();
        }

        return null;
    }

    /**
     * Text the link to the member: the time is kept, and the member hears of
     * it by SMS once the change is saved (PaymentLinkSentToMember).
     *
     * @throws PaymentRefused when the link can't be texted now
     */
    public function sendToMember(CarbonImmutable $now): void
    {
        $refusal = $this->refusalToSendBySms($now);

        if ($refusal !== null) {
            throw $refusal;
        }

        $this->sms_sent_at = $now;
        $this->save();

        PaymentLinkSentToMember::dispatch($this);
    }

    /**
     * Ask Chapa, with the gym's own key, whether the member has paid, and
     * record the payment if so. A link that is already settled isn't asked
     * about again.
     *
     * @throws ChapaRequestFailed
     */
    public function check(ChapaAccount $chapaAccount): void
    {
        if ($this->settled_at !== null) {
            return;
        }

        $this->settle(app(ChapaClient::class)->verify($chapaAccount->secret_key, $this->tx_ref));
    }

    /**
     * Record the member's payment, as Chapa reports it. Nothing happens unless
     * Chapa says it succeeded for exactly what the link asked for, and a link
     * is settled only once, so Chapa telling us twice records one payment.
     * When the membership no longer owes the amount (it was paid another way,
     * or cancelled), Chapa has taken money that is not due: the link is marked
     * refund needed, for the gym to refund from its Chapa dashboard. A link
     * for a plan first creates the membership, starting after the member's
     * last one, so a membership sold at the desk meanwhile is never
     * overlapped; a member who left the gym meanwhile needs a refund.
     */
    public function settle(ChapaTransaction $transaction): void
    {
        DB::transaction(function () use ($transaction): void {
            $paymentLink = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();

            if ($paymentLink->settled_at !== null || ! $transaction->pays($paymentLink)) {
                return;
            }

            $paymentLink->chapa_reference = $transaction->reference;
            $paymentLink->settled_at = CarbonImmutable::now();

            $paidFor = match (true) {
                $paymentLink->isToBuyTraining() => $paymentLink->trainingPack ?? $paymentLink->buyTheTraining(),
                $paymentLink->training_pack_id !== null => $paymentLink->trainingPack,
                $paymentLink->isToBuyClassPass() => $paymentLink->classPass ?? $paymentLink->buyTheClassPass(),
                $paymentLink->class_pass_id !== null => $paymentLink->classPass,
                $paymentLink->invoice_id !== null => $paymentLink->invoice,
                default => $paymentLink->membership ?? $paymentLink->buyThePlan(),
            };

            if ($paidFor === null) {
                $paymentLink->status = PaymentLinkStatus::RefundNeeded;
                $paymentLink->save();
                PaymentLinkNeedsRefund::dispatch($paymentLink);

                return;
            }

            try {
                $payment = Payment::receive(
                    paidFor: $paidFor,
                    amount: $paymentLink->amount,
                    method: PaymentMethod::Chapa,
                    reference: $transaction->reference,
                    branch: $paymentLink->branch,
                    paidOn: $paymentLink->organization->today(),
                    receivedBy: null,
                );
            } catch (PaymentRefused) {
                $paymentLink->status = PaymentLinkStatus::RefundNeeded;
                $paymentLink->save();
                PaymentLinkNeedsRefund::dispatch($paymentLink);

                return;
            }

            $paymentLink->status = PaymentLinkStatus::Paid;
            $paymentLink->payment()->associate($payment);
            $paymentLink->save();
        });

        $this->refresh();
    }

    /**
     * The member paying the link.
     *
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /**
     * The plan the member is buying, for a link to buy one. A plan archived
     * since is still sold: the member paid for it.
     *
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class)->withTrashed();
    }

    /**
     * The promo code a link to buy a plan was opened with, if any. A code
     * archived since is still honoured: the member paid its price (ADR 0030).
     *
     * @return BelongsTo<PromoCode, $this>
     */
    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class)->withTrashed();
    }

    /**
     * The discount group whose price a link to buy a plan asks, if any. A
     * group archived since is still honoured: the member paid its price
     * (ADR 0032).
     *
     * @return BelongsTo<DiscountGroup, $this>
     */
    public function discountGroup(): BelongsTo
    {
        return $this->belongsTo(DiscountGroup::class)->withTrashed();
    }

    /**
     * The membership the link pays, or the one bought through it once paid.
     *
     * @return BelongsTo<Membership, $this>
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /**
     * The training the link pays what is owed on, or the one bought through
     * it once paid (ADR 0053).
     *
     * @return BelongsTo<TrainingPack, $this>
     */
    public function trainingPack(): BelongsTo
    {
        return $this->belongsTo(TrainingPack::class);
    }

    /**
     * The training package the member is buying, for a link to buy one. A
     * package archived since is still sold: the member paid for it.
     *
     * @return BelongsTo<TrainingPackage, $this>
     */
    public function trainingPackage(): BelongsTo
    {
        return $this->belongsTo(TrainingPackage::class)->withTrashed();
    }

    /**
     * The trainer the member chose, for a link to buy training.
     *
     * @return BelongsTo<Staff, $this>
     */
    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'trainer_staff_id')->withTrashed();
    }

    /**
     * The class pass paid for, owed or bought (ADR 0057).
     *
     * @return BelongsTo<ClassPass, $this>
     */
    public function classPass(): BelongsTo
    {
        return $this->belongsTo(ClassPass::class);
    }

    /**
     * The class pass type to buy, if the link buys one (ADR 0057).
     *
     * @return BelongsTo<ClassPassType, $this>
     */
    public function classPassType(): BelongsTo
    {
        return $this->belongsTo(ClassPassType::class)->withTrashed();
    }

    /**
     * The branch the payment is for.
     *
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'created_by_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'cancelled_by_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'refunded_by_staff_id')->withTrashed();
    }

    /**
     * The payment the link became, once Chapa confirmed it.
     *
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * The invoice the link pays, if it pays one (ADR 0071).
     *
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * Links still waiting for the member to pay.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->where('status', PaymentLinkStatus::Pending);
    }

    /**
     * Links to buy something in the app, a plan or training, rather than to
     * pay what is owed: a member has one open at a time (ADR 0053).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function purchases(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNotNull('plan_id')->orWhereNotNull('training_package_id')->orWhereNotNull('class_pass_type_id'));
    }

    /**
     * Links for any of the branches; every one when the branches are null
     * (every branch). See ADR 0025.
     *
     * @param  Builder<self>  $query
     * @param  list<int>|null  $branchIds
     */
    #[Scope]
    protected function forAnyOf(Builder $query, ?array $branchIds): void
    {
        if ($branchIds !== null) {
            $query->whereIn('branch_id', $branchIds);
        }
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => AsMoney::class.':amount_minor,currency',
            'list_amount' => AsMoney::class.':list_amount_minor,currency',
            'status' => PaymentLinkStatus::class,
            'settled_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'refunded_at' => 'immutable_datetime',
            'sms_sent_at' => 'immutable_datetime',
        ];
    }
}
