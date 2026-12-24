<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\LogsMoneyChanges;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * What receptionists may agree on their own when a member pays in parts
 * (ADR 0077), set by the gym's owners: the most parts, and the most days
 * until the last one. No parts means only owners and managers agree any.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $most_parts
 * @property int $most_days
 */
class AgreementLimits extends Model
{
    use BelongsToOrganization, LogsMoneyChanges;

    public const HIGHEST_MOST_DAYS = 366;

    protected $table = 'agreement_limits';

    /**
     * What every gym starts with.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'most_parts' => 3,
        'most_days' => 30,
    ];

    /**
     * The gym's limits, the ones every gym starts with when its owners never
     * set any.
     */
    public static function of(Organization $gym): self
    {
        return self::query()->where('organization_id', $gym->id)->first()
            ?? (new self)->forceFill(['organization_id' => $gym->id]);
    }

    public function set(int $mostParts, int $mostDays): void
    {
        $this->forceFill(['most_parts' => $mostParts, 'most_days' => $mostDays])->save();
    }

    /**
     * Whether the staff member may agree any parts, as far as the limits go.
     */
    public function letAgree(Staff $staff): bool
    {
        return $this->most_parts > 0 || PaymentAgreement::mayGoPastTheLimits($staff);
    }

    /**
     * The latest day the last part may be due, when parts were first agreed
     * for the sale on the given day.
     */
    public function lastDayFrom(CarbonImmutable $firstAgreedOn): CarbonImmutable
    {
        return $firstAgreedOn->addDays($this->most_days);
    }

    protected function moneyChangeAction(): ActivityAction
    {
        return ActivityAction::AgreementLimitsSet;
    }

    /**
     * @return array<string, int>|null
     */
    protected function moneyChangeDetails(bool $created): ?array
    {
        if (! $created && ! $this->wasChanged(['most_parts', 'most_days'])) {
            return null;
        }

        return ['most_parts' => $this->most_parts, 'most_days' => $this->most_days];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'most_parts' => 'integer',
            'most_days' => 'integer',
        ];
    }
}
