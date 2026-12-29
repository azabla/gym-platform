<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Models;

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\PlatformLog;
use App\Domains\Identity\Models\PasswordLink;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Enums\SuspensionCause;
use App\Domains\Organizations\Events\GymClosed;
use App\Domains\Organizations\Events\GymOpened;
use App\Domains\Organizations\Events\GymResumed;
use App\Domains\Organizations\Exceptions\GymSuspensionRefused;
use App\Domains\Organizations\Onboarding\NewGym;
use App\Domains\Organizations\Policies\OrganizationPolicy;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Language\Language;
use Carbon\CarbonImmutable;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

#[Fillable(['name', 'slug', 'message_language'])]
#[UseFactory(OrganizationFactory::class)]
#[UsePolicy(OrganizationPolicy::class)]
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory;

    /**
     * Slugs the panels use for their own pages, so no gym can take them.
     */
    public const RESERVED_SLUGS = ['login', 'logout', 'register', 'password-reset', 'email-verification', 'profile', 'tenant', 'new', 'admin'];

    /** How long after closing a gym its people's personal data is erased (ADR 0048). */
    public const DAYS_UNTIL_ERASED = 90;

    /**
     * Open a gym: the gym, its first branch and its owner, in one go. The
     * owner then gets an SMS to set their password, or to sign in with the
     * one they have, and adds the rest of the staff themselves. See
     * ADR 0019 and ADR 0042.
     *
     * @param  User|null  $by  the platform admin, or null for a command on the server
     */
    public static function open(NewGym $newGym, ?User $by = null): Staff
    {
        $gym = new self(['name' => $newGym->name, 'slug' => $newGym->slug, 'message_language' => $newGym->messageLanguage]);
        $gym->forceFill(['timezone' => $newGym->timezone]);

        $owner = DB::transaction(function () use ($gym, $newGym, $by): Staff {
            $gym->save();
            PlatformLog::record(PlatformAction::GymOpened, $by, $gym, ['name' => $gym->name, 'slug' => $gym->slug]);

            return app(CurrentOrganization::class)->run($gym, function () use ($gym, $newGym): Staff {
                $gym->branches()->create(['name' => $newGym->branchName, 'code' => 'MAIN']);

                $owner = Staff::add(User::forPhone($newGym->ownerPhone, $newGym->ownerName), StaffRole::Owner);

                GymOpened::dispatch($gym);

                return $owner;
            });
        });

        PasswordLink::invite($owner->user, $gym->name);

        return $owner;
    }

    /**
     * The same defaults as the database columns, so a new gym knows its time
     * zone and message language before it is saved.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'timezone' => 'Africa/Addis_Ababa',
        'message_language' => 'en',
    ];

    /**
     * Change what the platform set when it opened the gym. The slug stays:
     * it is the gym's address in links, the apps and printed QR codes.
     * See ADR 0042.
     */
    public function changeDetails(string $name, string $timezone, Language $messageLanguage, ?User $by = null): void
    {
        DB::transaction(function () use ($name, $timezone, $messageLanguage, $by): void {
            $gym = self::query()->lockForUpdate()->findOrFail($this->getKey());
            $changes = PlatformLog::changes(
                ['name' => $gym->name, 'timezone' => $gym->timezone, 'message_language' => $gym->message_language->value],
                ['name' => $name, 'timezone' => $timezone, 'message_language' => $messageLanguage->value],
            );

            $this->forceFill(['name' => $name, 'timezone' => $timezone, 'message_language' => $messageLanguage])->save();

            if ($changes !== []) {
                PlatformLog::record(PlatformAction::GymEdited, $by, $this, $changes);
            }
        });
    }

    /**
     * Send the first owner their link to set a password again, if they have
     * none yet. Earlier links stop working.
     *
     * @return bool whether it was sent
     */
    public function inviteOwnerAgain(User $by): bool
    {
        $owner = $this->firstOwner();

        if ($owner === null || $owner->user->password !== null) {
            return false;
        }

        DB::transaction(function () use ($owner, $by): void {
            PlatformLog::record(PlatformAction::OwnerInvited, $by, $this);
            PasswordLink::invite($owner->user, $this->name);
        });

        return true;
    }

    /**
     * Pause the gym: its staff, its members' app and its door stop working
     * and it sends nothing, but everything it has stays (ADR 0043).
     *
     * @throws GymSuspensionRefused when it is already paused or no reason is given
     */
    public function suspend(User $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw GymSuspensionRefused::noReason();
        }

        DB::transaction(function () use ($by, $reason): void {
            $gym = self::query()->lockForUpdate()->findOrFail($this->getKey());

            if ($gym->suspended_at !== null) {
                throw GymSuspensionRefused::alreadyPaused();
            }

            $now = CarbonImmutable::now();
            $suspension = new GymSuspension;
            $suspension->forceFill([
                'organization_id' => $this->getKey(),
                'suspended_at' => $now,
                'suspended_by_user_id' => $by->getKey(),
                'reason' => trim($reason),
            ])->save();

            $this->forceFill(['suspended_at' => $now])->save();
            PlatformLog::record(PlatformAction::GymPaused, $by, $this, ['reason' => trim($reason)]);
        });
    }

    /**
     * Resume a paused gym: everything works again as it was, and memberships
     * get back the days it was shut (ADR 0048).
     *
     * @throws GymSuspensionRefused when it isn't paused
     */
    public function resume(User $by, ?string $note = null): void
    {
        DB::transaction(function () use ($by, $note): void {
            $gym = self::query()->lockForUpdate()->findOrFail($this->getKey());

            if ($gym->suspended_at === null) {
                throw GymSuspensionRefused::notPaused();
            }

            if ($gym->closed_at !== null) {
                throw GymSuspensionRefused::closed();
            }

            GymSuspension::query()->acrossOrganizations()
                ->where('organization_id', $this->getKey())
                ->whereNull('resumed_at')
                ->update(['resumed_at' => CarbonImmutable::now(), 'resumed_by_user_id' => $by->getKey(), 'resume_note' => blank($note) ? null : trim((string) $note)]);

            $this->forceFill(['suspended_at' => null])->save();
            PlatformLog::record(PlatformAction::GymResumed, $by, $this, ['note' => blank($note) ? null : trim((string) $note)]);
            $this->announceResumed($gym->suspended_at);
        });
    }

    /**
     * Close the gym for good (ADR 0048): it stops as a pause does, its owners
     * can still download their data, and its people's personal data is
     * erased after 90 days unless an admin reopens it first. A paused gym's
     * pause becomes the closing, from the day it was paused.
     *
     * @throws GymSuspensionRefused when it is already closed or no reason is given
     */
    public function close(User $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw GymSuspensionRefused::noReason();
        }

        DB::transaction(function () use ($by, $reason): void {
            $gym = self::query()->lockForUpdate()->findOrFail($this->getKey());

            if ($gym->closed_at !== null) {
                throw GymSuspensionRefused::alreadyClosed();
            }

            $now = CarbonImmutable::now();

            GymSuspension::query()->acrossOrganizations()
                ->where('organization_id', $this->getKey())
                ->whereNull('resumed_at')
                ->update(['resumed_at' => $now, 'resumed_by_user_id' => $by->getKey(), 'resume_note' => 'Closed for good.']);

            $closing = new GymSuspension;
            $closing->forceFill([
                'organization_id' => $this->getKey(),
                'suspended_at' => $now,
                'suspended_by_user_id' => $by->getKey(),
                'cause' => SuspensionCause::Closed,
                'reason' => trim($reason),
            ])->save();

            $this->forceFill([
                'suspended_at' => $gym->suspended_at ?? $now,
                'closed_at' => $now,
                'erase_on' => $this->today()->addDays(self::DAYS_UNTIL_ERASED),
            ])->save();

            PlatformLog::record(PlatformAction::GymClosed, $by, $this, ['reason' => trim($reason)]);

            GymClosed::dispatch($this);
        });
    }

    /**
     * Reopen a closed gym before its data is erased: it works again as
     * before, and memberships get back the days it was shut.
     *
     * @throws GymSuspensionRefused when it isn't closed, or was erased
     */
    public function reopen(User $by, ?string $note = null): void
    {
        DB::transaction(function () use ($by, $note): void {
            $gym = self::query()->lockForUpdate()->findOrFail($this->getKey());

            if ($gym->closed_at === null) {
                throw GymSuspensionRefused::notClosed();
            }

            if ($gym->erased_at !== null) {
                throw GymSuspensionRefused::erased();
            }

            GymSuspension::query()->acrossOrganizations()
                ->where('organization_id', $this->getKey())
                ->whereNull('resumed_at')
                ->update(['resumed_at' => CarbonImmutable::now(), 'resumed_by_user_id' => $by->getKey(), 'resume_note' => blank($note) ? 'Reopened.' : trim((string) $note)]);

            $this->forceFill(['suspended_at' => null, 'closed_at' => null, 'erase_on' => null])->save();
            PlatformLog::record(PlatformAction::GymReopened, $by, $this, ['note' => blank($note) ? null : trim((string) $note)]);
            $this->announceResumed($gym->suspended_at);
        });
    }

    /**
     * Mark a closed gym erased, first thing in its erasure, so its money log
     * may then be deleted (ADR 0048). It can't be reopened after this.
     */
    public function markErased(): void
    {
        $this->forceFill(['erased_at' => CarbonImmutable::now()])->save();
    }

    /**
     * Note that the owners were told their data is erased in a week.
     */
    public function markEraseReminderSent(): void
    {
        $this->forceFill(['erase_reminder_sent_at' => CarbonImmutable::now()])->save();
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    public function isErased(): bool
    {
        return $this->erased_at !== null;
    }

    /**
     * Pause the gym for an unpaid invoice, as the platform itself rather than
     * an admin (ADR 0045). A gym already paused stays as it is.
     *
     * @return bool whether it was paused now
     */
    public function suspendForUnpaidBill(string $reason): bool
    {
        return DB::transaction(function () use ($reason): bool {
            $gym = self::query()->lockForUpdate()->findOrFail($this->getKey());

            if ($gym->suspended_at !== null) {
                return false;
            }

            $now = CarbonImmutable::now();
            $suspension = new GymSuspension;
            $suspension->forceFill([
                'organization_id' => $this->getKey(),
                'suspended_at' => $now,
                'cause' => SuspensionCause::UnpaidBill,
                'reason' => $reason,
            ])->save();

            $this->forceFill(['suspended_at' => $now])->save();

            return true;
        });
    }

    /**
     * Resume the gym when its unpaid bill is settled (paid, or given more
     * time), but only a pause for an unpaid bill: a pause by an admin stays
     * until an admin resumes it.
     *
     * @return bool whether it was resumed now
     */
    public function resumeFromUnpaidBill(string $note, ?User $by = null): bool
    {
        return DB::transaction(function () use ($note, $by): bool {
            self::query()->lockForUpdate()->findOrFail($this->getKey());

            $resumed = GymSuspension::query()->acrossOrganizations()
                ->where('organization_id', $this->getKey())
                ->whereNull('resumed_at')
                ->where('cause', SuspensionCause::UnpaidBill)
                ->update(['resumed_at' => CarbonImmutable::now(), 'resumed_by_user_id' => $by?->getKey(), 'resume_note' => $note]);

            if ($resumed === 0) {
                return false;
            }

            $pausedAt = self::query()->whereKey($this->getKey())->value('suspended_at');
            $this->forceFill(['suspended_at' => null])->save();
            $this->announceResumed($pausedAt === null ? null : CarbonImmutable::parse((string) $pausedAt));

            return true;
        });
    }

    /**
     * Announce the days the gym was shut, from the day it was paused through
     * yesterday, where it is: none when it is resumed the day it was paused.
     */
    private function announceResumed(?CarbonImmutable $pausedAt): void
    {
        if ($pausedAt === null) {
            return;
        }

        $firstPausedDay = CarbonImmutable::parse($pausedAt->setTimezone($this->timezone)->toDateString());
        $lastPausedDay = $this->today()->subDay();

        if ($lastPausedDay->lessThan($firstPausedDay)) {
            return;
        }

        GymResumed::dispatch($this, $firstPausedDay, $lastPausedDay);
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /**
     * Whether the gym is paused, by the platform, for an unpaid bill.
     */
    public function isSuspendedForUnpaidBill(): bool
    {
        return $this->isSuspended() && GymSuspension::query()->acrossOrganizations()
            ->where('organization_id', $this->getKey())
            ->whereNull('resumed_at')
            ->where('cause', SuspensionCause::UnpaidBill)
            ->exists();
    }

    /**
     * Every time the gym was paused, newest first.
     *
     * @return HasMany<GymSuspension, $this>
     */
    public function suspensions(): HasMany
    {
        return $this->hasMany(GymSuspension::class)->acrossOrganizations()->latest('suspended_at');
    }

    /**
     * Gyms that aren't paused: the ones scheduled work and messages are for.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull('suspended_at');
    }

    /**
     * Gyms not closed for good, paused or not: the ones the platform bills.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notClosed(Builder $query): void
    {
        $query->whereNull('closed_at');
    }

    /**
     * The owner the platform added when it opened the gym: the first owner,
     * if one is still there.
     */
    public function firstOwner(): ?Staff
    {
        return Staff::query()->acrossOrganizations()
            ->where('organization_id', $this->getKey())
            ->where('role', StaffRole::Owner)
            ->orderBy('id')
            ->first();
    }

    /**
     * The language the gym's members get messages in, unless a member has
     * chosen their own. See ADR 0034.
     */
    public function messageLanguage(): Language
    {
        return $this->message_language;
    }

    /** @return HasMany<Branch, $this> */
    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /** @return HasMany<Staff, $this> */
    public function staff(): HasMany
    {
        return $this->hasMany(Staff::class);
    }

    /**
     * Today's date where the gym is, at midnight in the application's time zone,
     * so it compares directly with date columns. Use it instead of now() for
     * anything that depends on the day.
     */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->timezone)->toDateString());
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'message_language' => Language::class,
            'suspended_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'erase_on' => 'immutable_date',
            'erased_at' => 'immutable_datetime',
            'erase_reminder_sent_at' => 'immutable_datetime',
        ];
    }
}
