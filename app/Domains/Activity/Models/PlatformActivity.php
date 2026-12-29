<?php

declare(strict_types=1);

namespace App\Domains\Activity\Models;

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One thing a platform admin did, to which gym if any, and what changed
 * (ADR 0083). It belongs to the platform, not to a gym. Written only by
 * PlatformLog::record(), in the same transaction as the action, and never
 * changed or deleted.
 *
 * @property int $id
 * @property int|null $user_id null when it was done with a command on the server
 * @property int|null $organization_id
 * @property PlatformAction $action
 * @property array<string, scalar|null> $details
 * @property CarbonImmutable $occurred_at
 * @property-read User|null $admin
 * @property-read Organization|null $gym
 */
#[Table('platform_activity')]
class PlatformActivity extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('What platform admins did is never changed.'));
        static::deleting(fn (): never => throw new LogicException('What platform admins did is never deleted.'));
    }

    /** @return BelongsTo<User, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'organization_id' => 'integer',
            'action' => PlatformAction::class,
            'details' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }
}
