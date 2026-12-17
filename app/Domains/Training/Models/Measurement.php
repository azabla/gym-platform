<?php

declare(strict_types=1);

namespace App\Domains\Training\Models;

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Exceptions\ProgressRefused;
use App\Domains\Training\Policies\MeasurementPolicy;
use Carbon\CarbonImmutable;
use Database\Factories\MeasurementFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A member's body measurements on a day (ADR 0074): any of the fixed set of
 * measures (Measure), at least one, recorded by the member in the app or by
 * a staff member. It reaches the member's open goals it gets to. BMI is worked out from the weight and the latest height
 * known, never stored.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $member_id
 * @property CarbonImmutable $taken_on
 * @property float|null $weight
 * @property float|null $height
 * @property float|null $body_fat
 * @property float|null $muscle_mass
 * @property float|null $waist
 * @property float|null $chest
 * @property float|null $hips
 * @property float|null $arm
 * @property float|null $thigh
 * @property int|null $resting_heart_rate
 * @property string|null $note
 * @property int|null $recorded_by_staff_id
 */
#[UseFactory(MeasurementFactory::class)]
#[UsePolicy(MeasurementPolicy::class)]
class Measurement extends Model
{
    /** @use HasFactory<MeasurementFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * Record the member's measurements on the day, by a staff member or, with
     * none, by the member. Values are rounded to the tenth (whole beats for
     * the heart rate); a measure left out or null isn't measured.
     *
     * @param  array<string, float|int|string|null>  $values  keyed by Measure value
     *
     * @throws ProgressRefused
     */
    public static function record(Member $member, CarbonImmutable $takenOn, array $values, ?Staff $by, ?string $note = null): self
    {
        $measured = [];

        foreach (Measure::cases() as $measure) {
            $value = $values[$measure->value] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $value = round((float) $value, $measure->decimals());

            if ($value < $measure->least() || $value > $measure->most()) {
                throw ProgressRefused::outOfRange($measure);
            }

            $measured[$measure->value] = $value;
        }

        $refusal = match (true) {
            $member->trashed() => ProgressRefused::memberArchived(),
            $measured === [] => ProgressRefused::nothingMeasured(),
            $takenOn->greaterThan(Organization::query()->findOrFail($member->organization_id)->today()) => ProgressRefused::inTheFuture(),
            default => null,
        };

        if ($refusal !== null) {
            throw $refusal;
        }

        return DB::transaction(function () use ($member, $takenOn, $measured, $note, $by): self {
            $measurement = new self;
            $measurement->forceFill([
                ...$measured,
                'organization_id' => $member->organization_id,
                'member_id' => $member->id,
                'taken_on' => $takenOn->toDateString(),
                'note' => blank($note) ? null : trim((string) $note),
                'recorded_by_staff_id' => $by?->id,
            ])->save();

            ProgressGoal::reachedBy($measurement);

            return $measurement;
        });
    }

    /**
     * Body mass index from a weight in kg and a height in cm, to the tenth.
     */
    public static function bmiFrom(float $weight, float $height): float
    {
        return round($weight / (($height / 100) ** 2), 1);
    }

    public function valueOf(Measure $measure): ?float
    {
        $value = $this->getAttribute($measure->value);

        return $value === null ? null : (float) $value;
    }

    /**
     * The measures taken, with their values, in the Measure order.
     *
     * @return array<string, float>
     */
    public function values(): array
    {
        $values = [];

        foreach (Measure::cases() as $measure) {
            $value = $this->valueOf($measure);

            if ($value !== null) {
                $values[$measure->value] = $value;
            }
        }

        return $values;
    }

    /**
     * This entry's BMI: its weight with its own height or the latest the
     * member had measured on or before its day; null without both.
     */
    public function bmi(): ?float
    {
        $height = $this->height ?? self::query()
            ->where('member_id', $this->member_id)
            ->whereNotNull('height')
            ->where('taken_on', '<=', $this->taken_on->toDateString())
            ->orderByDesc('taken_on')
            ->orderByDesc('id')
            ->value('height');

        return $this->weight === null || $height === null ? null : self::bmiFrom((float) $this->weight, (float) $height);
    }

    /**
     * The latest value of each measure the member has had taken, with its
     * day, in the Measure order.
     *
     * @return array<string, array{value: float, taken_on: CarbonImmutable}>
     */
    public static function latestOf(Member $member): array
    {
        return self::endsOf($member, latest: true);
    }

    /**
     * The first value of each measure the member had taken, with its day.
     *
     * @return array<string, array{value: float, taken_on: CarbonImmutable}>
     */
    public static function firstOf(Member $member): array
    {
        return self::endsOf($member, latest: false);
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'recorded_by_staff_id')->withTrashed();
    }

    /**
     * @return array<string, array{value: float, taken_on: CarbonImmutable}>
     */
    private static function endsOf(Member $member, bool $latest): array
    {
        $entries = self::query()->where('member_id', $member->id)
            ->orderBy('taken_on', $latest ? 'desc' : 'asc')
            ->orderBy('id', $latest ? 'desc' : 'asc')
            ->get();
        $ends = [];

        foreach (Measure::cases() as $measure) {
            $entry = $entries->first(fn (self $entry): bool => $entry->valueOf($measure) !== null);

            if ($entry instanceof self) {
                $ends[$measure->value] = ['value' => (float) $entry->valueOf($measure), 'taken_on' => $entry->taken_on];
            }
        }

        return $ends;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'taken_on' => 'immutable_date',
            'weight' => 'float',
            'height' => 'float',
            'body_fat' => 'float',
            'muscle_mass' => 'float',
            'waist' => 'float',
            'chest' => 'float',
            'hips' => 'float',
            'arm' => 'float',
            'thigh' => 'float',
            'resting_heart_rate' => 'integer',
        ];
    }
}
