<?php

declare(strict_types=1);

namespace App\Domains\Announcements\Models;

use App\Domains\Announcements\Events\RepeatingAnnouncementStopped;
use App\Domains\Announcements\Exceptions\AnnouncementRefused;
use App\Domains\Announcements\Policies\RepeatingAnnouncementPolicy;
use App\Domains\Members\Models\Audience;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Repeats\Repetition;
use Carbon\CarbonImmutable;
use Database\Factories\RepeatingAnnouncementFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * An announcement that repeats to a saved audience (ADR 0066), monthly or
 * weekly. Each run is an announcement to the audience, made a day before
 * it goes, so it can be changed or cancelled alone, and sent by
 * announcements:send-due to whoever is in the audience then. A run missed
 * while the gym was paused is not made up.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $created_by_staff_id
 * @property int $audience_id
 * @property string $title
 * @property string $body
 * @property string $frequency
 * @property int $day
 * @property string $time
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property CarbonImmutable|null $next_run_at
 * @property CarbonImmutable|null $stopped_at
 */
#[UseFactory(RepeatingAnnouncementFactory::class)]
#[UsePolicy(RepeatingAnnouncementPolicy::class)]
class RepeatingAnnouncement extends Model
{
    /** @use HasFactory<RepeatingAnnouncementFactory> */
    use BelongsToOrganization, HasFactory;

    /** How long ahead of its time a run is made. */
    public const MADE_HOURS_AHEAD = 24;

    /**
     * Start an announcement repeating to the audience.
     *
     * @throws AnnouncementRefused for an archived audience
     */
    public static function start(Staff $by, Audience $audience, Repetition $repetition, string $title, string $body): self
    {
        if ($audience->trashed()) {
            throw AnnouncementRefused::audienceArchived();
        }

        $repeating = new self;
        $repeating->forceFill([
            'organization_id' => $by->organization_id,
            'created_by_staff_id' => $by->id,
            'audience_id' => $audience->id,
            'title' => trim($title),
            'body' => trim($body),
            ...$repetition->toArray(),
            'next_run_at' => $repetition->nextAfter(CarbonImmutable::now()),
        ])->save();

        return $repeating;
    }

    /**
     * Change what it says, its audience or when it repeats; runs already
     * made keep theirs.
     *
     * @param  array{audience?: Audience, title?: string, body?: string, repetition?: Repetition}  $changes
     *
     * @throws AnnouncementRefused for an archived audience
     */
    public function change(array $changes): void
    {
        $audience = $changes['audience'] ?? null;

        if ($audience !== null && $audience->trashed()) {
            throw AnnouncementRefused::audienceArchived();
        }

        $values = array_filter([
            'audience_id' => $audience?->id,
            'title' => isset($changes['title']) ? trim($changes['title']) : null,
            'body' => isset($changes['body']) ? trim($changes['body']) : null,
        ], fn (mixed $value): bool => $value !== null);

        if (isset($changes['repetition']) && $this->stopped_at === null) {
            $values = [...$values, ...$changes['repetition']->toArray(), 'next_run_at' => $changes['repetition']->nextAfter(CarbonImmutable::now())];
        }

        $this->forceFill($values)->save();
    }

    /**
     * Stop it: no more runs, and the run made but not yet sent is cancelled.
     */
    public function stop(): void
    {
        DB::transaction(function (): void {
            $this->forceFill(['stopped_at' => CarbonImmutable::now(), 'next_run_at' => null])->save();
            $this->runs()->whereNull('sent_at')->whereNull('cancelled_at')->get()
                ->each(fn (Announcement $run): bool => $run->cancel());
        });
    }

    /**
     * Make the runs due within a day, at the gym. Returns how many were made:
     * none while its platform plan doesn't include offers (ADR 0081), and
     * those missed then are skipped, as when it was paused.
     */
    public static function makeDue(Organization $gym): int
    {
        if (! app(Packages::class)->includes(Feature::Offers, $gym)) {
            return 0;
        }

        $made = 0;

        self::query()->running()
            ->where('organization_id', $gym->id)
            ->where('next_run_at', '<=', CarbonImmutable::now()->addHours(self::MADE_HOURS_AHEAD))
            ->orderBy('id')
            ->each(function (self $repeating) use (&$made): void {
                $made += $repeating->makeNextRun() === null ? 0 : 1;
            });

        return $made;
    }

    /**
     * Make the next run, once, if it is within a day: a run whose time has
     * already passed (the gym was paused) is skipped for the next one. An
     * archived audience stops it.
     */
    public function makeNextRun(): ?Announcement
    {
        $now = CarbonImmutable::now();
        $runAt = $this->next_run_at;

        if ($this->stopped_at !== null || $runAt === null || $runAt->greaterThan($now->addHours(self::MADE_HOURS_AHEAD))) {
            return null;
        }

        $audience = $this->audience()->firstOrFail();

        if ($audience->trashed()) {
            $this->stop();
            RepeatingAnnouncementStopped::dispatch($this);

            return null;
        }

        $repetition = $this->repetition();

        return DB::transaction(function () use ($runAt, $now, $repetition, $audience): ?Announcement {
            $claimed = $this->newQueryWithoutScopes()
                ->whereKey($this->id)
                ->where('next_run_at', $runAt)
                ->update(['next_run_at' => $repetition->nextAfter($runAt->lessThanOrEqualTo($now) ? $now : $runAt)]) === 1;
            $this->refresh();

            if (! $claimed || $runAt->lessThanOrEqualTo($now)) {
                return null;
            }

            $run = Announcement::post(
                Staff::query()->withTrashed()->findOrFail($this->created_by_staff_id),
                $this->title,
                $this->body,
                sendAt: $runAt,
                audience: $audience,
            );
            $run->forceFill(['repeating_announcement_id' => $this->id])->save();

            return $run;
        });
    }

    public function repetition(): Repetition
    {
        return new Repetition(
            $this->frequency,
            $this->day,
            $this->time,
            Organization::query()->findOrFail($this->organization_id)->timezone,
            $this->starts_on->toDateString(),
            $this->ends_on?->toDateString(),
        );
    }

    /**
     * Repeating announcements not stopped.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function running(Builder $query): void
    {
        $query->whereNull('stopped_at');
    }

    /**
     * Repeating announcements a manager sees: those they made. Owners see every one.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $query->when($staff->role !== StaffRole::Owner, fn (Builder $query): Builder => $query->where('created_by_staff_id', $staff->id));
    }

    /** @return BelongsTo<Audience, $this> */
    public function audience(): BelongsTo
    {
        return $this->belongsTo(Audience::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'created_by_staff_id')->withTrashed();
    }

    /**
     * Its runs, each an announcement.
     *
     * @return HasMany<Announcement, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(Announcement::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'day' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'next_run_at' => 'immutable_datetime',
            'stopped_at' => 'immutable_datetime',
        ];
    }
}
