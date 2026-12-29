<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Models;

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\PlatformLog;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\PlatformBilling\Enums\PlanRequestOutcome;
use App\Domains\PlatformBilling\Events\PlanRequestDeclined;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\PlatformBilling\Exceptions\PlanRequestRefused;
use App\Domains\PlatformBilling\SubscriptionTerms;
use Carbon\CarbonImmutable;
use Database\Factories\PlanRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * An owner asking the platform for another plan (ADR 0081). A gym has one
 * waiting at a time. A platform admin accepts it, which changes the gym's
 * plan, or declines it and says why; an owner may take it back first. Moving
 * the gym to the plan it asked for by hand accepts it too.
 *
 * @property int $id
 * @property int $platform_plan_id
 * @property int $asked_by_staff_id
 * @property string|null $note
 * @property PlanRequestOutcome|null $outcome null while it waits
 * @property CarbonImmutable|null $answered_at
 * @property int|null $answered_by_user_id
 * @property string|null $decline_reason
 * @property CarbonImmutable $created_at
 * @property-read PlatformPlan $plan
 * @property-read Staff $askedBy
 * @property-read User|null $answeredBy
 */
#[UseFactory(PlanRequestFactory::class)]
class PlanRequest extends Model
{
    /** @use HasFactory<PlanRequestFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * Ask for a plan the platform offers, other than the gym's own.
     *
     * @throws PlanRequestRefused
     */
    public static function ask(Staff $owner, PlatformPlan $plan, ?string $note = null): self
    {
        return DB::transaction(function () use ($owner, $plan, $note): self {
            $subscription = self::lockSubscription((int) $owner->organization_id);

            if ($subscription === null) {
                throw PlanRequestRefused::notBilled();
            }

            if ($subscription->platform_plan_id === $plan->getKey()) {
                throw PlanRequestRefused::onItAlready();
            }

            if ($plan->isRetired()) {
                throw PlanRequestRefused::notOffered();
            }

            if (self::query()->acrossOrganizations()->where('organization_id', $owner->organization_id)->waiting()->exists()) {
                throw PlanRequestRefused::oneWaiting();
            }

            $request = new self;
            $request->forceFill([
                'organization_id' => $owner->organization_id,
                'platform_plan_id' => $plan->getKey(),
                'asked_by_staff_id' => $owner->getKey(),
                'note' => blank($note) ? null : trim((string) $note),
            ])->save();

            return $request->setRelation('plan', $plan);
        });
    }

    /**
     * The gym's last request, waiting or answered.
     */
    public static function latestOf(Organization $gym): ?self
    {
        return self::query()->acrossOrganizations()->where('organization_id', $gym->getKey())->with('plan')->latest('id')->first();
    }

    /**
     * The gym's request still to be answered.
     */
    public static function waitingOf(Organization $gym): ?self
    {
        return self::query()->acrossOrganizations()->where('organization_id', $gym->getKey())->waiting()->with('plan')->first();
    }

    /**
     * Change the gym's plan as agreed, which may differ from what was asked.
     *
     * @throws BillingRefused when it is answered already, or the terms can't be given
     */
    public function accept(SubscriptionTerms $terms, User $admin): void
    {
        DB::transaction(function () use ($terms, $admin): void {
            $subscription = self::lockSubscription((int) $this->organization_id);
            $this->lockWaiting(BillingRefused::requestAnswered());

            if ($subscription === null) {
                throw BillingRefused::notBilled();
            }

            $this->answer(PlanRequestOutcome::Accepted, $admin);
            $subscription->change($terms, $admin, asAsked: true);
        });
    }

    /**
     * @throws BillingRefused when it is answered already or no reason is given
     */
    public function decline(User $admin, string $reason): void
    {
        if (trim($reason) === '') {
            throw BillingRefused::noDeclineReason();
        }

        DB::transaction(function () use ($admin, $reason): void {
            $this->lockWaiting(BillingRefused::requestAnswered());
            $this->answer(PlanRequestOutcome::Declined, $admin, trim($reason));
            PlatformLog::record(PlatformAction::PlanRequestDeclined, $admin, $this->organization, ['plan' => $this->plan->name, 'reason' => trim($reason)]);

            PlanRequestDeclined::dispatch($this);
        });
    }

    /**
     * An owner takes it back.
     *
     * @throws PlanRequestRefused when the platform has answered it
     */
    public function withdraw(): void
    {
        DB::transaction(function (): void {
            $this->lockWaiting(PlanRequestRefused::answered());
            $this->answer(PlanRequestOutcome::Withdrawn);
        });
    }

    /**
     * The gym was moved to a plan: its waiting request for that plan is
     * accepted. Called by GymSubscription::change(), in its transaction.
     *
     * @return bool whether there was one
     */
    public static function acceptedBy(GymSubscription $subscription, ?User $admin): bool
    {
        $request = self::query()->acrossOrganizations()
            ->where('organization_id', $subscription->organization_id)
            ->where('platform_plan_id', $subscription->platform_plan_id)
            ->waiting()
            ->lockForUpdate()
            ->first();

        $request?->answer(PlanRequestOutcome::Accepted, $admin);

        return $request !== null;
    }

    public function isWaiting(): bool
    {
        return $this->answered_at === null;
    }

    /**
     * Requests still to be answered.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function waiting(Builder $query): void
    {
        $query->whereNull('answered_at');
    }

    /** @return BelongsTo<PlatformPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(PlatformPlan::class, 'platform_plan_id');
    }

    /**
     * Read by platform admins too, who act in no gym.
     *
     * @return BelongsTo<Staff, $this>
     */
    public function askedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'asked_by_staff_id')->withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by_user_id');
    }

    /**
     * The gym's subscription is locked first everywhere, so asking, changing
     * and answering at the same moment wait for each other.
     */
    private static function lockSubscription(int $gymId): ?GymSubscription
    {
        return GymSubscription::query()->acrossOrganizations()->where('organization_id', $gymId)->with('plan')->lockForUpdate()->first();
    }

    private function lockWaiting(BillingRefused|PlanRequestRefused $whenAnswered): void
    {
        $now = self::query()->acrossOrganizations()->lockForUpdate()->findOrFail($this->getKey());

        if (! $now->isWaiting()) {
            throw $whenAnswered;
        }
    }

    private function answer(PlanRequestOutcome $outcome, ?User $admin = null, ?string $reason = null): void
    {
        $this->forceFill([
            'outcome' => $outcome,
            'answered_at' => CarbonImmutable::now(),
            'answered_by_user_id' => $admin?->getKey(),
            'decline_reason' => $reason,
        ])->save();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform_plan_id' => 'integer',
            'asked_by_staff_id' => 'integer',
            'outcome' => PlanRequestOutcome::class,
            'answered_at' => 'immutable_datetime',
            'answered_by_user_id' => 'integer',
        ];
    }
}
