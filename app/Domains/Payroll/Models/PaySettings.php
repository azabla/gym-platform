<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Models;

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\LogsMoneyChanges;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Payroll\Policies\PayPolicy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * How a gym works out pay (ADR 0080), set by its owners: whether income tax
 * and pension are taken, for those whose pay says so, and what an extra hour
 * is worth next to an ordinary one. Months already approved keep what they
 * had.
 *
 * @property bool $takes_tax
 * @property bool $takes_pension
 * @property int $extra_hours_percent
 */
#[UsePolicy(PayPolicy::class)]
class PaySettings extends Model
{
    use BelongsToOrganization, LogsMoneyChanges;

    public const LEAST_EXTRA_HOURS_PERCENT = 100;

    public const MOST_EXTRA_HOURS_PERCENT = 300;

    protected $table = 'pay_settings';

    /**
     * What every gym starts with.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'takes_tax' => false,
        'takes_pension' => false,
        'extra_hours_percent' => 150,
    ];

    /**
     * The gym's settings, the ones every gym starts with when its owners
     * never set any.
     */
    public static function of(Organization $gym): self
    {
        return self::query()->where('organization_id', $gym->id)->first()
            ?? (new self)->forceFill(['organization_id' => $gym->id]);
    }

    public function set(bool $takesTax, bool $takesPension, int $extraHoursPercent): void
    {
        $this->forceFill([
            'takes_tax' => $takesTax,
            'takes_pension' => $takesPension,
            'extra_hours_percent' => $extraHoursPercent,
        ])->save();
    }

    protected function moneyChangeAction(): ActivityAction
    {
        return ActivityAction::PaySettingsSet;
    }

    /**
     * @return array<string, bool|int>|null
     */
    protected function moneyChangeDetails(bool $created): ?array
    {
        if (! $created && ! $this->wasChanged(['takes_tax', 'takes_pension', 'extra_hours_percent'])) {
            return null;
        }

        return ['takes_tax' => $this->takes_tax, 'takes_pension' => $this->takes_pension, 'extra_hours_percent' => $this->extra_hours_percent];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'takes_tax' => 'boolean',
            'takes_pension' => 'boolean',
            'extra_hours_percent' => 'integer',
        ];
    }
}
