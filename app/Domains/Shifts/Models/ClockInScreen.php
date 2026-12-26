<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Models;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shifts\Policies\ClockInScreenPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A screen at a branch, such as the tablet at the door, that shows the code
 * staff clock in and out with (ADR 0079). An owner or manager sets it up once
 * in its browser, which alone holds the token, so nobody can see the code
 * from home. The code is 4 digits and changes every minute; the one before
 * still works, for whoever is still typing it.
 *
 * @property int $id
 * @property int $branch_id
 * @property string $name
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $created_at
 */
#[UsePolicy(ClockInScreenPolicy::class)]
class ClockInScreen extends Model
{
    use BelongsToOrganization;

    public const DIGITS = 4;

    private const SECONDS = 60;

    /** How often being seen is written down, in minutes. */
    private const SEEN_EVERY_MINUTES = 5;

    /**
     * Never in arrays or JSON, even by accident.
     *
     * @var list<string>
     */
    protected $hidden = ['secret', 'token_hash'];

    /**
     * Set up a screen at the branch.
     *
     * @return array{0: self, 1: string} the screen, and the token for its browser to keep
     */
    public static function setUp(Branch $branch, string $name, Staff $by): array
    {
        $token = Str::random(64);

        $screen = new self;
        $screen->forceFill([
            'organization_id' => $branch->organization_id,
            'branch_id' => $branch->id,
            'name' => trim($name),
            'token_hash' => hash('sha256', $token),
            'secret' => base64_encode(random_bytes(32)),
            'set_up_by_staff_id' => $by->id,
        ])->save();

        return [$screen, $token];
    }

    /**
     * The working screen whose browser holds the token, if any.
     */
    public static function holding(string $token): ?self
    {
        return $token === '' ? null : static::query()->working()->where('token_hash', hash('sha256', $token))->first();
    }

    /**
     * The staff member's branches where a screen shows the code to clock in
     * with: none once the gym's platform plan doesn't include shifts (ADR 0081).
     *
     * @return Collection<int, Branch>
     */
    public static function branchesOf(Staff $staff): Collection
    {
        if (! app(Packages::class)->includes(Feature::Shifts)) {
            return new Collection;
        }

        $branchIds = static::query()->working()->distinct()->pluck('branch_id')->map(fn (mixed $id): int => (int) $id)->all();

        return $branchIds === [] ? new Collection : $staff->branchesWorkedAt()->whereIn('id', $branchIds)->values();
    }

    /**
     * Whether the code is one a screen at the branch shows, or showed a
     * minute ago.
     */
    public static function anyShows(Branch $branch, string $code, CarbonImmutable $now): bool
    {
        $minute = self::minuteOf($now);

        foreach (static::query()->working()->where('branch_id', $branch->id)->get() as $screen) {
            if (hash_equals($screen->codeAt($minute), $code) || hash_equals($screen->codeAt($minute - 1), $code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The code it shows now.
     */
    public function code(CarbonImmutable $now): string
    {
        return $this->codeAt(self::minuteOf($now));
    }

    /**
     * Whether it was set up, and not yet removed, at the moment.
     */
    public function workedAt(CarbonImmutable $moment): bool
    {
        return $this->created_at?->lessThanOrEqualTo($moment) === true
            && ($this->removed_at === null || $this->removed_at->greaterThan($moment));
    }

    /**
     * Whether it still shows its code: once the gym's platform plan doesn't
     * include shifts, only while someone at the branch has yet to clock out
     * (ADR 0081).
     */
    public function showsTheCode(): bool
    {
        return app(Packages::class)->includes(Feature::Shifts)
            || ClockIn::query()->counted()->where('branch_id', $this->branch_id)->whereNull('clocked_out_at')->exists();
    }

    /**
     * How many seconds until the code changes.
     */
    public function secondsLeft(CarbonImmutable $now): int
    {
        return self::SECONDS - $now->getTimestamp() % self::SECONDS;
    }

    /**
     * Write down that the screen is still in use, every few minutes.
     */
    public function seen(CarbonImmutable $now): void
    {
        if ($this->last_seen_at === null || $this->last_seen_at->lessThan($now->subMinutes(self::SEEN_EVERY_MINUTES))) {
            $this->forceFill(['last_seen_at' => $now->utc()])->save();
        }
    }

    /**
     * Stop it showing codes; those it showed no longer work.
     */
    public function remove(CarbonImmutable $now): void
    {
        $this->forceFill(['removed_at' => $now->utc()])->save();
    }

    private function codeAt(int $minute): string
    {
        $mac = hash_hmac('sha256', "CLOCK|{$minute}", (string) base64_decode((string) $this->getAttribute('secret'), true));

        return str_pad((string) (hexdec(substr($mac, 0, 12)) % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    private static function minuteOf(CarbonImmutable $now): int
    {
        return intdiv($now->getTimestamp(), self::SECONDS);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function working(Builder $query): void
    {
        $query->whereNull('removed_at');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function setUpBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'set_up_by_staff_id')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'secret' => 'encrypted',
            'last_seen_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
