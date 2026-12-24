<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Models;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * After how many minutes a gym calls someone late, or gone early (ADR 0079),
 * set by its owners. Every gym starts at 10.
 *
 * @property int $late_after_minutes
 */
class ShiftSettings extends Model
{
    use BelongsToOrganization;

    public const MOST_LATE_AFTER_MINUTES = 120;

    protected $table = 'shift_settings';

    /**
     * What every gym starts with.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'late_after_minutes' => 10,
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

    public function set(int $lateAfterMinutes): void
    {
        $this->forceFill(['late_after_minutes' => $lateAfterMinutes])->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'late_after_minutes' => 'integer',
        ];
    }
}
