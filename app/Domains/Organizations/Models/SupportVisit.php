<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Models;

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\PlatformLog;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Events\SupportVisitStarted;
use App\Domains\Organizations\Exceptions\SupportVisitRefused;
use App\Domains\Organizations\Policies\SupportVisitPolicy;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A platform admin's visit to a gym's staff panel to help it, read-only, for
 * an hour unless ended sooner (ADR 0048): who came, why and when. The gym's
 * owners are told when it starts and see every visit. Written only here.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $user_id
 * @property string $reason
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable|null $ended_at
 * @property-read User $admin
 */
#[UsePolicy(SupportVisitPolicy::class)]
class SupportVisit extends Model
{
    use BelongsToOrganization;

    /** How long support access lasts. */
    public const MINUTES = 60;

    /**
     * Open the gym's staff panel to the admin, read-only, for an hour. An
     * admin already visiting the gym carries on with that visit.
     *
     * @throws SupportVisitRefused when they aren't a platform admin or give no reason
     */
    public static function start(User $admin, Organization $gym, string $reason): self
    {
        if ($admin->is_platform_admin !== true) {
            throw SupportVisitRefused::notAnAdmin();
        }

        if (trim($reason) === '') {
            throw SupportVisitRefused::noReason();
        }

        $open = self::openFor($admin, $gym);

        if ($open !== null) {
            return $open;
        }

        return DB::transaction(function () use ($admin, $gym, $reason): self {
            $now = CarbonImmutable::now();
            $visit = new self;
            $visit->forceFill([
                'organization_id' => $gym->getKey(),
                'user_id' => $admin->getKey(),
                'reason' => trim($reason),
                'started_at' => $now,
                'ends_at' => $now->addMinutes(self::MINUTES),
            ])->save();

            PlatformLog::record(PlatformAction::SupportVisitStarted, $admin, $gym, ['reason' => trim($reason)]);
            SupportVisitStarted::dispatch($visit);

            return $visit;
        });
    }

    /**
     * The admin's visit to the gym still open, if any.
     */
    public static function openFor(User $admin, Organization $gym): ?self
    {
        return self::query()->acrossOrganizations()
            ->where('organization_id', $gym->getKey())
            ->where('user_id', $admin->getKey())
            ->open()
            ->latest('started_at')
            ->first();
    }

    /**
     * End the visit now, if it is still open.
     */
    public function end(): void
    {
        if ($this->isOpen()) {
            $this->forceFill(['ended_at' => CarbonImmutable::now()])->save();
        }
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null && $this->ends_at->isFuture();
    }

    /**
     * When the visit ended or will end.
     */
    public function endedOrEndsAt(): CarbonImmutable
    {
        return $this->ended_at ?? $this->ends_at;
    }

    /**
     * Visits not ended and not run out.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereNull('ended_at')->where('ends_at', '>', CarbonImmutable::now());
    }

    /** @return BelongsTo<User, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
        ];
    }
}
