<?php

declare(strict_types=1);

namespace App\Domains\Members\Models;

use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Policies\AudiencePolicy;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Database\Factories\AudienceFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use InvalidArgumentException;

/**
 * A saved audience (ADR 0065): a name and the Members list filters that
 * find its members. Who is in it is worked out each time it is used, by
 * App\Audiences\AudienceMembers, for the staff member's branches.
 * Archiving (a soft delete) stops it being chosen again.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $created_by_staff_id
 * @property string $name
 * @property array<string, mixed> $rules
 */
#[UseFactory(AudienceFactory::class)]
#[UsePolicy(AudiencePolicy::class)]
class Audience extends Model
{
    /** @use HasFactory<AudienceFactory> */
    use BelongsToOrganization, HasFactory, SoftDeletes;

    /**
     * Save an audience at the staff member's gym.
     *
     * @throws InvalidArgumentException for no rules at all
     */
    public static function named(Staff $createdBy, string $name, AudienceRules $rules): self
    {
        if ($rules->isEmpty()) {
            throw new InvalidArgumentException('An audience needs at least one filter.');
        }

        $audience = new self;
        $audience->forceFill([
            'organization_id' => $createdBy->organization_id,
            'created_by_staff_id' => $createdBy->id,
            'name' => trim($name),
            'rules' => $rules->toArray(),
        ])->save();

        return $audience;
    }

    /**
     * Change its name, its rules or both.
     *
     * @throws InvalidArgumentException for no rules at all
     */
    public function change(?string $name = null, ?AudienceRules $rules = null): void
    {
        if ($rules !== null && $rules->isEmpty()) {
            throw new InvalidArgumentException('An audience needs at least one filter.');
        }

        $this->forceFill(array_filter([
            'name' => $name !== null ? trim($name) : null,
            'rules' => $rules?->toArray(),
        ], fn (mixed $value): bool => $value !== null))->save();
    }

    public function audienceRules(): AudienceRules
    {
        return AudienceRules::fromArray($this->rules);
    }

    /** @return BelongsTo<Staff, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'created_by_staff_id')->withTrashed();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rules' => 'array',
        ];
    }
}
