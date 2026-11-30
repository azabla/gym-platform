<?php

declare(strict_types=1);

namespace App\Domains\Training\Models;

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Currency;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainerRateKind;
use App\Domains\Training\Policies\TrainerRatePolicy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What a trainer earns for each session they give (ADR 0052): a percentage
 * of the session's share of the training's price, or a fixed amount. What a
 * session earned is fixed on it when it is marked, so changing the rate
 * changes only sessions marked afterwards. Every change is in the money log.
 *
 * @property TrainerRateKind $kind
 * @property int|null $percent
 */
#[UsePolicy(TrainerRatePolicy::class)]
class TrainerRate extends Model
{
    use BelongsToOrganization;

    /**
     * Set what the trainer earns: a percentage (0 to 100) or a fixed amount
     * a session.
     */
    public static function setFor(Staff $trainer, TrainerRateKind $kind, int|Money $value, Staff $setBy): self
    {
        if (($kind === TrainerRateKind::Percent) !== is_int($value) || (is_int($value) && ($value < 0 || $value > 100)) || ($value instanceof Money && $value->isNegative())) {
            throw new InvalidArgumentException('A rate is a percentage from 0 to 100, or an amount of money a session.');
        }

        return DB::transaction(function () use ($trainer, $kind, $value, $setBy): self {
            $rate = static::query()->where('trainer_staff_id', $trainer->id)->lockForUpdate()->first() ?? new self;
            $was = $rate->exists ? $rate->describe() : null;

            $rate->organization_id = $trainer->organization_id;
            $rate->trainer_staff_id = $trainer->id;
            $rate->kind = $kind;
            $rate->percent = is_int($value) ? $value : null;
            $rate->amount_minor = $value instanceof Money ? $value->minor : null;
            $rate->currency = $value instanceof Money ? $value->currency->value : null;
            $rate->set_by_staff_id = $setBy->id;
            $rate->save();

            Activity::record(ActivityAction::TrainerRateSet, $trainer, $setBy, null, [
                'trainer' => $trainer->user->name,
                'rate' => $rate->describe(),
                'was' => $was,
            ]);

            return $rate;
        });
    }

    /**
     * What the trainer earns for one session of the pack, or null when they
     * have no rate set.
     */
    public static function earnedFor(TrainingPack $pack): ?Money
    {
        $rate = static::query()->where('trainer_staff_id', $pack->trainer_staff_id)->first();

        return $rate?->earnedForASessionOf($pack);
    }

    /**
     * What one session of the pack earns at this rate: the percentage of the
     * pack's price shared over its sessions, rounded down, or the amount.
     */
    public function earnedForASessionOf(TrainingPack $pack): Money
    {
        if ($this->kind === TrainerRateKind::PerSession) {
            return $this->amount();
        }

        $sessionShare = intdiv($pack->price->minor, max(1, $pack->sessions_count));

        return Money::ofMinor(intdiv($sessionShare * (int) $this->percent, 100), $pack->price->currency);
    }

    /**
     * The fixed amount a session, for a per-session rate.
     */
    public function amount(): Money
    {
        return Money::ofMinor((int) $this->amount_minor, Currency::from((string) ($this->currency ?? Currency::ETB->value)));
    }

    /**
     * "20%" or "300.00 ETB", what a session earns, as the money log keeps it.
     */
    public function describe(): string
    {
        return $this->kind === TrainerRateKind::Percent ? "{$this->percent}%" : $this->amount()->format();
    }

    /** @return BelongsTo<Staff, $this> */
    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'trainer_staff_id')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => TrainerRateKind::class,
            'percent' => 'integer',
            'amount_minor' => 'integer',
        ];
    }
}
