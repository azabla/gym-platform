<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Models;

use App\Domains\Memberships\Enums\LeadNoteKind;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An entry in a lead's history (ADR 0075): a call, text, visit or note a
 * staff member logged, or what happened to the lead, with who and when.
 * Added only through the lead, and erased with it.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $lead_id
 * @property LeadNoteKind $kind
 * @property string $body
 * @property int|null $staff_id
 * @property CarbonImmutable $created_at
 */
class LeadNote extends Model
{
    use BelongsToOrganization;

    public const UPDATED_AT = null;

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => LeadNoteKind::class,
            'created_at' => 'immutable_datetime',
        ];
    }
}
