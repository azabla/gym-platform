<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Models;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One correction of when someone came or went (ADR 0079): the times before
 * and after, who made it and why. Without times before, it was recorded by
 * hand; without times after, it was removed. Never changed or deleted.
 *
 * @property string $reason
 * @property CarbonImmutable|null $was_in_at
 * @property CarbonImmutable|null $was_out_at
 * @property CarbonImmutable|null $in_at
 * @property CarbonImmutable|null $out_at
 */
class ClockInChange extends Model
{
    use BelongsToOrganization;

    /** @return BelongsTo<ClockIn, $this> */
    public function clockIn(): BelongsTo
    {
        return $this->belongsTo(ClockIn::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'changed_by_staff_id')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'was_in_at' => 'immutable_datetime',
            'was_out_at' => 'immutable_datetime',
            'in_at' => 'immutable_datetime',
            'out_at' => 'immutable_datetime',
        ];
    }
}
