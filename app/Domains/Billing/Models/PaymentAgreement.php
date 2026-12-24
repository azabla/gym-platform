<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Balances\AgreementStanding;
use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Enums\AgreementStatus;
use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Billing\Events\PartsAgreed;
use App\Domains\Billing\Exceptions\AgreementRefused;
use App\Domains\Billing\Policies\PaymentAgreementPolicy;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Dates\ReadableDate;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;
use Database\Factories\PaymentAgreementFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What a member and the desk agreed about the money owed on one membership,
 * training pack or class pass (ADR 0077): parts, each so much by a day,
 * adding up to what was owed. Payments fill them in order, however they are
 * taken; which are paid or late is worked out by standingsOf(), never
 * stored. A sale has one running agreement, and agreeing again ends the one
 * before. Receptionists stay within the gym's AgreementLimits.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $member_id
 * @property int|null $membership_id
 * @property int|null $training_pack_id
 * @property int|null $class_pass_id
 * @property int $agreed_by_staff_id
 * @property CarbonImmutable $agreed_on
 * @property string|null $note
 * @property CarbonImmutable|null $ended_at
 * @property string|null $end_reason
 * @property-read Collection<int, AgreedPart> $parts
 */
#[UseFactory(PaymentAgreementFactory::class)]
#[UsePolicy(PaymentAgreementPolicy::class)]
class PaymentAgreement extends Model
{
    /** @use HasFactory<PaymentAgreementFactory> */
    use BelongsToOrganization, HasFactory;

    public const MOST_PARTS = 12;

    /** Who may agree more than the gym's limits, agree again once a part is late, and end an agreement. */
    public const ROLES_PAST_THE_LIMITS = [StaffRole::Owner, StaffRole::Manager];

    /** Days between suggested parts when there are more than the limits have room for. */
    private const DAYS_BETWEEN_PARTS = 30;

    /**
     * The price of what is paid in parts, null once it is cancelled.
     */
    private const PRICE_SQL = 'COALESCE('
        .'(SELECT memberships.price_minor FROM memberships WHERE memberships.id = payment_agreements.membership_id AND memberships.cancelled_at IS NULL), '
        .'(SELECT training_packs.price_minor FROM training_packs WHERE training_packs.id = payment_agreements.training_pack_id AND training_packs.cancelled_at IS NULL), '
        .'(SELECT class_passes.price_minor FROM class_passes WHERE class_passes.id = payment_agreements.class_pass_id AND class_passes.cancelled_at IS NULL))';

    /**
     * What is still owed on it, in minor units; it takes the refund type.
     */
    private const OWED_SQL = '('.self::PRICE_SQL.' - (SELECT COALESCE(SUM(CASE WHEN payments.type = ? THEN -payments.amount_minor ELSE payments.amount_minor END), 0) FROM payments WHERE payments.voided_at IS NULL AND '
        .'(payments.membership_id = payment_agreements.membership_id OR payments.training_pack_id = payment_agreements.training_pack_id OR payments.class_pass_id = payment_agreements.class_pass_id)))';

    /**
     * Whether a part is late: one's date has passed, and more is owed than
     * the parts due from today on. It takes today, the refund type and today.
     */
    private const LATE_SQL = 'EXISTS (SELECT 1 FROM agreed_parts WHERE agreed_parts.payment_agreement_id = payment_agreements.id AND agreed_parts.due_on < ?) AND '
        .self::OWED_SQL.' > (SELECT COALESCE(SUM(agreed_parts.amount_minor), 0) FROM agreed_parts WHERE agreed_parts.payment_agreement_id = payment_agreements.id AND agreed_parts.due_on >= ?)';

    /**
     * Agree how the member pays what is still owed on the sale. The sale is
     * locked first, as when a payment is taken, so the parts add up to what
     * is owed. An agreement already running for it is replaced.
     *
     * @param  list<array{due_on: CarbonImmutable, amount: Money}>  $parts  in order
     *
     * @throws AgreementRefused
     */
    public static function agree(Membership|TrainingPack|ClassPass $sale, array $parts, Staff $by, ?string $note = null): self
    {
        return DB::transaction(function () use ($sale, $parts, $by, $note): self {
            $sale = $sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $gym = Organization::query()->findOrFail($sale->organization_id);
            $running = self::runningFor($sale);

            $refusal = self::refusalOfParts($sale, $parts, $gym->today());

            if ($refusal !== null) {
                throw $refusal;
            }

            $pastTheLimits = self::refusalPastTheLimits($sale, $parts, $gym, $running);

            if ($pastTheLimits !== null && ! self::mayGoPastTheLimits($by)) {
                throw $pastTheLimits;
            }

            $running?->forceFill(['ended_at' => CarbonImmutable::now(), 'ended_by_staff_id' => $by->id])->save();

            $agreement = new self;
            $agreement->forceFill([
                'organization_id' => $sale->organization_id,
                'member_id' => $sale->member_id,
                self::columnOf($sale) => $sale->id,
                'agreed_by_staff_id' => $by->id,
                'agreed_on' => $gym->today()->toDateString(),
                'note' => blank($note) ? null : trim((string) $note),
            ])->save();

            foreach ($parts as $index => $part) {
                (new AgreedPart)->forceFill([
                    'organization_id' => $sale->organization_id,
                    'payment_agreement_id' => $agreement->id,
                    'number' => $index + 1,
                    'due_on' => $part['due_on']->toDateString(),
                    'amount' => $part['amount'],
                ])->save();
            }

            // Flagged when it goes past what the desk may agree on its own.
            Activity::record(ActivityAction::PartsAgreed, $agreement, $by, $agreement->branchId(), [
                'for' => $agreement->saleName(),
                'member' => $agreement->member?->full_name,
                'total' => self::sumOf($parts),
                'parts' => count($parts),
                'last_on' => $parts[count($parts) - 1]['due_on'],
                'replaced' => $running !== null,
                'past_the_limits' => $pastTheLimits !== null,
            ], flagged: $pastTheLimits !== null);

            PartsAgreed::dispatch($agreement);

            return $agreement;
        });
    }

    /**
     * End it without another in its place: the money is still owed, with no
     * dates. The policy lets only owners and managers do it.
     *
     * @throws AgreementRefused
     */
    public function end(Staff $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw AgreementRefused::noReason();
        }

        DB::transaction(function () use ($by, $reason): void {
            if (self::query()->lockForUpdate()->findOrFail($this->id)->ended_at !== null) {
                throw AgreementRefused::alreadyEnded();
            }

            $this->forceFill(['ended_at' => CarbonImmutable::now(), 'ended_by_staff_id' => $by->id, 'end_reason' => trim($reason)])->save();

            Activity::record(ActivityAction::AgreementEnded, $this, $by, $this->branchId(), [
                'for' => $this->saleName(),
                'member' => $this->member?->full_name,
                'reason' => trim($reason),
            ]);
        });
    }

    /**
     * Parts to start from when agreeing: what is owed split evenly in whole
     * birr, the first today and the rest spread over the days the gym's
     * limits give. More parts than they have room for are a month apart.
     *
     * @return list<array{due_on: CarbonImmutable, amount: Money}>
     */
    public static function suggest(Membership|TrainingPack|ClassPass $sale, int $parts): array
    {
        $parts = max(1, min($parts, self::MOST_PARTS));
        $gym = Organization::query()->findOrFail($sale->organization_id);
        $today = $gym->today();
        $limits = AgreementLimits::of($gym);
        $owed = Payment::balanceOf($sale)->balanceDue;
        $daysLeft = max(0, (int) $today->diffInDays($limits->lastDayFrom(self::firstAgreedOn($sale) ?? $today)));

        if ($parts === 1) {
            return [['due_on' => $today->addDays($daysLeft === 0 ? self::DAYS_BETWEEN_PARTS : $daysLeft), 'amount' => $owed]];
        }

        $step = $parts <= $limits->most_parts && $daysLeft >= $parts - 1 ? intdiv($daysLeft, $parts - 1) : self::DAYS_BETWEEN_PARTS;
        $perMajor = $owed->currency->minorPerMajor();
        $each = intdiv(intdiv($owed->minor, $perMajor), $parts) * $perMajor;
        $amounts = $each === 0
            ? $owed->allocate(...array_fill(0, $parts, 1))
            : [$owed->subtract(Money::ofMinor($each * ($parts - 1), $owed->currency)), ...array_fill(0, $parts - 1, Money::ofMinor($each, $owed->currency))];

        return array_map(
            fn (Money $amount, int $index): array => ['due_on' => $today->addDays($step * $index), 'amount' => $amount],
            $amounts,
            array_keys($amounts),
        );
    }

    /**
     * Whether the staff member may agree more than the gym's limits.
     */
    public static function mayGoPastTheLimits(Staff $staff): bool
    {
        return in_array($staff->role, self::ROLES_PAST_THE_LIMITS, true);
    }

    /**
     * The agreement running for the sale, if one is.
     */
    public static function runningFor(Membership|TrainingPack|ClassPass $sale): ?self
    {
        return self::runningForEach([$sale])[$sale->id] ?? null;
    }

    /**
     * The agreements running for the sales, all of one kind, keyed by the
     * sale's id, with their parts.
     *
     * @param  array<int, Membership|TrainingPack|ClassPass>  $sales
     * @return array<int, self>
     */
    public static function runningForEach(array $sales): array
    {
        $first = reset($sales);

        if ($first === false) {
            return [];
        }

        $column = self::columnOf($first);
        $running = [];

        foreach (self::query()->running()->whereIn($column, array_map(fn (Membership|TrainingPack|ClassPass $sale): int => $sale->id, $sales))->with('parts')->get() as $agreement) {
            $running[(int) $agreement->getAttribute($column)] = $agreement;
        }

        return $running;
    }

    /**
     * What to pay on the sale now: what is late or due today, or the next
     * part; everything owed when no parts are agreed.
     */
    public static function dueNowOn(Membership|TrainingPack|ClassPass $sale): Money
    {
        $running = self::runningFor($sale);

        return $running === null
            ? Payment::balanceOf($sale)->balanceDue
            : $running->standingOn(Organization::query()->findOrFail($sale->organization_id)->today())->dueNow;
    }

    /**
     * What the members are late with, for the desk: for each member with a
     * late part, their late agreements and how they stand.
     *
     * @param  array<int, int>  $memberIds
     * @return array<int, list<array{agreement: self, standing: AgreementStanding}>>
     */
    public static function lateOfMembers(array $memberIds, CarbonImmutable $today): array
    {
        $agreements = self::query()->whereIn('member_id', $memberIds)->withStatusOn(AgreementStatus::Late, $today)->orderBy('id')->get()->keyBy('id')->all();
        $late = [];

        foreach (self::standingsOf($agreements, $today) as $id => $standing) {
            $late[$agreements[$id]->member_id][] = ['agreement' => $agreements[$id], 'standing' => $standing];
        }

        return $late;
    }

    /**
     * How each of the agreements stands on the gym's day, keyed by agreement
     * id: the balances of all their sales are looked up together.
     *
     * @param  array<int, self>  $agreements
     * @return array<int, AgreementStanding>
     */
    public static function standingsOf(array $agreements, CarbonImmutable $today): array
    {
        $agreements = new Collection(array_values($agreements));
        $agreements->loadMissing(['parts', 'membership', 'trainingPack', 'classPass']);

        $memberships = Payment::balancesOf($agreements->pluck('membership')->filter()->all());
        $packs = Payment::balancesOfTraining($agreements->pluck('trainingPack')->filter()->all());
        $passes = Payment::balancesOfClassPasses($agreements->pluck('classPass')->filter()->all());
        $standings = [];

        foreach ($agreements as $agreement) {
            $balance = match (true) {
                $agreement->membership_id !== null => $memberships[$agreement->membership_id],
                $agreement->training_pack_id !== null => $packs[$agreement->training_pack_id],
                default => $passes[(int) $agreement->class_pass_id],
            };

            $standings[$agreement->id] = AgreementStanding::of($agreement, array_values($agreement->parts->all()), $balance, $today);
        }

        return $standings;
    }

    public function standingOn(CarbonImmutable $today): AgreementStanding
    {
        return self::standingsOf([$this], $today)[$this->id];
    }

    /**
     * Whether it no longer counts: replaced or ended by staff, or its sale
     * was cancelled, which owes nothing.
     */
    public function isEnded(): bool
    {
        return $this->ended_at !== null || $this->sale()->cancelled_at !== null;
    }

    /**
     * What is paid in parts: a membership, a training pack or a class pass,
     * exactly one.
     */
    public function sale(): Membership|TrainingPack|ClassPass
    {
        $sale = $this->membership ?? $this->trainingPack ?? $this->classPass;

        if ($sale === null) {
            throw new LogicException("Payment agreement {$this->id} is about nothing.");
        }

        return $sale;
    }

    /**
     * The plan's name, the training package's or the class pass's.
     */
    public function saleName(): string
    {
        $sale = $this->sale();

        return match (true) {
            $sale instanceof TrainingPack => (string) $sale->package?->name,
            $sale instanceof ClassPass => (string) $sale->passType?->name,
            default => (string) $sale->plan?->name,
        };
    }

    /**
     * The branch it belongs to: where the training or class pass was sold,
     * or the member's home branch for a membership, as for their balances.
     */
    public function branchId(): int
    {
        $sale = $this->sale();

        return (int) ($sale instanceof Membership ? $this->member?->home_branch_id : $sale->branch_id);
    }

    /**
     * Agreements not replaced or ended by staff.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function running(Builder $query): void
    {
        $query->whereNull('payment_agreements.ended_at');
    }

    /**
     * Agreements at the branches, as branchId() has them; every one when the
     * branches are null (every branch).
     *
     * @param  Builder<self>  $query
     * @param  list<int>|null  $branchIds
     */
    #[Scope]
    protected function atBranches(Builder $query, ?array $branchIds): void
    {
        if ($branchIds === null) {
            return;
        }

        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query
                ->whereNotNull('membership_id')
                ->whereIn('member_id', Member::query()->withTrashed()->homeAtAnyOf($branchIds)->select('id')))
            ->orWhereIn('training_pack_id', TrainingPack::query()->whereIn('branch_id', $branchIds)->select('id'))
            ->orWhereIn('class_pass_id', ClassPass::query()->whereIn('branch_id', $branchIds)->select('id')));
    }

    /**
     * Agreements with the status on the gym's day, as AgreementStanding
     * works it out, in SQL.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withStatusOn(Builder $query, AgreementStatus $status, CarbonImmutable $today): void
    {
        $counts = 'payment_agreements.ended_at IS NULL AND '.self::PRICE_SQL.' IS NOT NULL';
        $refund = PaymentType::Refund->value;

        match ($status) {
            AgreementStatus::Ended => $query->whereRaw("NOT ({$counts})"),
            AgreementStatus::Paid => $query->whereRaw($counts)->whereRaw(self::OWED_SQL.' <= 0', [$refund]),
            AgreementStatus::Late => $query->whereRaw($counts)->whereRaw(self::LATE_SQL, [$today->toDateString(), $refund, $today->toDateString()]),
            AgreementStatus::OnTime => $query->whereRaw($counts)->whereRaw(self::OWED_SQL.' > 0', [$refund])
                ->whereRaw('NOT ('.self::LATE_SQL.')', [$today->toDateString(), $refund, $today->toDateString()]),
        };
    }

    /**
     * Agreements with a part still to pay that is due on those days, both
     * included; a day left out doesn't narrow it.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withAPartToPayBetween(Builder $query, ?CarbonImmutable $from, ?CarbonImmutable $to): void
    {
        $query->running()->whereRaw(
            'EXISTS (SELECT 1 FROM agreed_parts WHERE agreed_parts.payment_agreement_id = payment_agreements.id AND agreed_parts.due_on >= ? AND agreed_parts.due_on <= ? AND '
            .self::OWED_SQL.' > (SELECT COALESCE(SUM(later.amount_minor), 0) FROM agreed_parts later WHERE later.payment_agreement_id = payment_agreements.id AND later.number > agreed_parts.number))',
            [$from?->toDateString() ?? '-infinity', $to?->toDateString() ?? 'infinity', PaymentType::Refund->value],
        );
    }

    /** @return HasMany<AgreedPart, $this> */
    public function parts(): HasMany
    {
        return $this->hasMany(AgreedPart::class)->orderBy('number');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /** @return BelongsTo<TrainingPack, $this> */
    public function trainingPack(): BelongsTo
    {
        return $this->belongsTo(TrainingPack::class);
    }

    /** @return BelongsTo<ClassPass, $this> */
    public function classPass(): BelongsTo
    {
        return $this->belongsTo(ClassPass::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function agreedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'agreed_by_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'ended_by_staff_id')->withTrashed();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'agreed_on' => 'immutable_date',
            'ended_at' => 'immutable_datetime',
        ];
    }

    /**
     * Why nobody may agree these parts for the sale, or null.
     *
     * @param  list<array{due_on: CarbonImmutable, amount: Money}>  $parts
     */
    private static function refusalOfParts(Membership|TrainingPack|ClassPass $sale, array $parts, CarbonImmutable $today): ?AgreementRefused
    {
        $balance = Payment::balanceOf($sale);

        return match (true) {
            $sale->cancelled_at !== null => AgreementRefused::saleCancelled(),
            ! $balance->balanceDue->isPositive() => AgreementRefused::nothingOwed(),
            count($parts) < ($balance->amountPaid->isPositive() ? 1 : 2) => AgreementRefused::tooFewParts(),
            count($parts) > self::MOST_PARTS => AgreementRefused::tooManyParts(self::MOST_PARTS),
            default => self::refusalOfDatesAndAmounts($parts, $balance, $today),
        };
    }

    /**
     * @param  list<array{due_on: CarbonImmutable, amount: Money}>  $parts
     */
    private static function refusalOfDatesAndAmounts(array $parts, MembershipBalance $balance, CarbonImmutable $today): ?AgreementRefused
    {
        $before = null;

        foreach ($parts as $part) {
            $refused = match (true) {
                ! $part['amount']->isPositive() => AgreementRefused::partWithoutAmount(),
                $part['due_on']->lessThan($today) => AgreementRefused::partInThePast(),
                $before !== null && $part['due_on']->lessThanOrEqualTo($before) => AgreementRefused::datesOutOfOrder(),
                default => null,
            };

            if ($refused !== null) {
                return $refused;
            }

            $before = $part['due_on'];
        }

        $sum = self::sumOf($parts);

        return $sum->equals($balance->balanceDue) ? null : AgreementRefused::notWhatIsOwed($sum, $balance->balanceDue);
    }

    /**
     * Why a receptionist may not agree these parts though owners and
     * managers may, or null. The days count from when parts were first
     * agreed for the sale, so agreeing again doesn't push the end on.
     *
     * @param  list<array{due_on: CarbonImmutable, amount: Money}>  $parts
     */
    private static function refusalPastTheLimits(Membership|TrainingPack|ClassPass $sale, array $parts, Organization $gym, ?self $running): ?AgreementRefused
    {
        $limits = AgreementLimits::of($gym);
        $lastDay = $limits->lastDayFrom(self::firstAgreedOn($sale) ?? $gym->today());

        return match (true) {
            $limits->most_parts === 0 => AgreementRefused::deskMayNotAgree(),
            $running !== null && $running->standingOn($gym->today())->isLate() => AgreementRefused::aPartIsLate(),
            count($parts) > $limits->most_parts => AgreementRefused::moreThanTheDeskMay($limits->most_parts),
            $parts[count($parts) - 1]['due_on']->greaterThan($lastDay) => AgreementRefused::laterThanTheDeskMay(ReadableDate::short($lastDay, app()->getLocale())),
            default => null,
        };
    }

    /**
     * The day parts were first agreed for the sale, or null when never.
     */
    private static function firstAgreedOn(Membership|TrainingPack|ClassPass $sale): ?CarbonImmutable
    {
        $day = self::query()->where(self::columnOf($sale), $sale->id)->min('agreed_on');

        return $day === null ? null : CarbonImmutable::parse((string) $day);
    }

    private static function columnOf(Membership|TrainingPack|ClassPass $sale): string
    {
        return match (true) {
            $sale instanceof TrainingPack => 'training_pack_id',
            $sale instanceof ClassPass => 'class_pass_id',
            default => 'membership_id',
        };
    }

    /**
     * @param  list<array{due_on: CarbonImmutable, amount: Money}>  $parts
     */
    private static function sumOf(array $parts): Money
    {
        return array_reduce($parts, fn (?Money $sum, array $part): Money => $sum === null ? $part['amount'] : $sum->add($part['amount'])) ?? Money::zero();
    }
}
