<?php

declare(strict_types=1);

namespace App\Domains\Members\Models;

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Identity\Models\User;
use App\Domains\Members\Enums\Gender;
use App\Domains\Members\Events\MemberErasureRequested;
use App\Domains\Members\Exceptions\MemberErasureRefused;
use App\Domains\Members\Policies\MemberPolicy;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Notifications\Enums\PushApp;
use App\Domains\Notifications\Models\PushToken;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Language\Language;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Carbon\CarbonImmutable;
use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

/**
 * A gym customer. Registered at a home branch, but welcome at every branch of
 * their gym. Archiving a member soft-deletes them. See ADR 0005.
 *
 * Messages to a member (ADR 0012) go to this record, so each gym has its own
 * inbox: by SMS to the member's phone, and by push to every phone signed in
 * with that number.
 */
#[Fillable(['full_name', 'phone', 'email', 'gender', 'date_of_birth', 'emergency_contact_name', 'emergency_contact_phone', 'message_language'])]
#[UseFactory(MemberFactory::class)]
#[UsePolicy(MemberPolicy::class)]
class Member extends Model
{
    /** @use HasFactory<MemberFactory> */
    use BelongsToOrganization, HasFactory, Notifiable, SoftDeletes;

    /** How long after an owner asks the member's details are erased (ADR 0049). */
    public const DAYS_UNTIL_ERASED = 30;

    /** Letters and digits that aren't mistaken for each other in a code read out loud: no I, O, 0 or 1. */
    private const REFERRAL_CODE_LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * Every member has a code of their own to share with friends from the
     * day they are registered (ADR 0076). It is made up, so it says nothing
     * about them.
     */
    protected static function booted(): void
    {
        static::creating(function (Member $member): void {
            $member->referral_code ??= self::newReferralCode($member->organization_id);
        });
    }

    /**
     * The gym's member with the invite code as a friend or staff member
     * typed it, ignoring capitals and spaces, if any.
     */
    public static function findByReferralCode(string $typed): ?self
    {
        $code = strtoupper(preg_replace('/\s+/', '', $typed) ?? '');

        return $code === '' ? null : static::query()->where('referral_code', $code)->first();
    }

    private static function newReferralCode(int $organizationId): string
    {
        do {
            $code = '';

            for ($i = 0; $i < 6; $i++) {
                $code .= self::REFERRAL_CODE_LETTERS[random_int(0, strlen(self::REFERRAL_CODE_LETTERS) - 1)];
            }
        } while (static::query()->acrossOrganizations()->withTrashed()->where('organization_id', $organizationId)->where('referral_code', $code)->exists());

        return $code;
    }

    /**
     * The member who sent them, if any (ADR 0076), archived or not.
     *
     * @return BelongsTo<Member, $this>
     */
    public function referredBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'referred_by_member_id')->withTrashed();
    }

    /**
     * The friends they sent who are members (ADR 0076).
     *
     * @return HasMany<Member, $this>
     */
    public function friendsSent(): HasMany
    {
        return $this->hasMany(self::class, 'referred_by_member_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function homeBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'home_branch_id');
    }

    /**
     * Whether the member wants pushes about the topic at this gym. Every topic
     * is on until the member turns it off; the inbox gets everything anyway.
     */
    public function wantsPushesAbout(NotificationTopic $topic): bool
    {
        return ($this->notification_preferences[$topic->value] ?? true) === true;
    }

    /**
     * Turn pushes about the given topics on or off, keeping the others.
     *
     * @param  array<string, bool>  $choices  by topic, such as ["visits" => false]
     */
    public function choosePushes(array $choices): void
    {
        $this->notification_preferences = [...($this->notification_preferences ?? []), ...$choices];
        $this->save();
    }

    /**
     * Whether pushes about each topic are on, by topic.
     *
     * @return array<string, bool>
     */
    public function pushPreferences(): array
    {
        $preferences = [];

        foreach (NotificationTopic::cases() as $topic) {
            $preferences[$topic->value] = $this->wantsPushesAbout($topic);
        }

        return $preferences;
    }

    /**
     * Archive the member and erase their details after 30 days, unless an
     * owner undoes it first (ADR 0049). Their memberships are cancelled and
     * they are told, once this commits.
     *
     * @throws MemberErasureRefused when no reason is given, or it was asked already
     */
    public function requestErasure(Staff $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw MemberErasureRefused::noReason();
        }

        if ($this->erase_requested_at !== null) {
            throw MemberErasureRefused::alreadyRequested();
        }

        DB::transaction(function () use ($by, $reason): void {
            $this->forceFill([
                'erase_requested_at' => CarbonImmutable::now(),
                'erase_requested_by_staff_id' => $by->getKey(),
                'erase_reason' => trim($reason),
                'erase_on' => $this->organization->today()->addDays(self::DAYS_UNTIL_ERASED),
            ])->save();

            if (! $this->trashed()) {
                $this->delete();
            }

            MemberErasureRequested::dispatch($this, $by);
        });
    }

    /**
     * Keep the member after all: they are back on the list, details intact.
     * Memberships cancelled when it was asked stay cancelled.
     *
     * @throws MemberErasureRefused when it wasn't asked, or is done
     */
    public function undoErasure(): void
    {
        if ($this->erased_at !== null) {
            throw MemberErasureRefused::alreadyErased();
        }

        if ($this->erase_requested_at === null) {
            throw MemberErasureRefused::notRequested();
        }

        DB::transaction(function (): void {
            $this->forceFill(['erase_requested_at' => null, 'erase_requested_by_staff_id' => null, 'erase_reason' => null, 'erase_on' => null])->save();
            $this->restore();
        });
    }

    public function isBeingErased(): bool
    {
        return $this->erase_requested_at !== null && $this->erased_at === null;
    }

    /**
     * Note in the money log that a copy of the member's data was taken, by a
     * staff member or, with none, by the member in the app (ADR 0049).
     */
    public function logDataCopy(?Staff $by): void
    {
        DB::transaction(fn (): ActivityRecord => Activity::record(ActivityAction::MemberDataCopied, $this, $by, $this->home_branch_id, [
            'by_member' => $by === null,
        ]));
    }

    /**
     * The language the member's SMS are written in: their own choice, else
     * their gym's. See ADR 0034.
     */
    public function messageLanguage(): Language
    {
        if ($this->message_language !== null) {
            return $this->message_language;
        }

        return $this->organization->messageLanguage();
    }

    /**
     * SMS goes to the member's phone.
     */
    public function routeNotificationForSms(): PhoneNumber
    {
        return PhoneNumber::of((string) $this->getAttribute('phone'));
    }

    /**
     * Pushes go to every phone signed in to the members app as the user with
     * the member's phone number (ADR 0035).
     *
     * @return Collection<int, PushToken>
     */
    public function routeNotificationForPush(): Collection
    {
        return PushToken::query()
            ->whereIn('user_id', User::query()->where('phone', $this->getAttribute('phone'))->select('id'))
            ->where('app', PushApp::Members->value)
            ->get();
    }

    /**
     * Members whose home branch is any of the branches; every member when the
     * branches are null (every branch). See ADR 0025.
     *
     * @param  Builder<self>  $query
     * @param  list<int>|null  $branchIds
     */
    #[Scope]
    protected function homeAtAnyOf(Builder $query, ?array $branchIds): void
    {
        if ($branchIds !== null) {
            $query->whereIn('home_branch_id', $branchIds);
        }
    }

    /**
     * Members whose name contains the text, or whose phone number contains its
     * digits ("0911 23" finds +251911234567). "%" and "_" match literally.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function search(Builder $query, string $text): void
    {
        $digits = ltrim(preg_replace('/\D/', '', $text) ?? '', '0');

        $query->where(function ($query) use ($text, $digits): void {
            $query->whereLike('full_name', '%'.addcslashes($text, '\\%_').'%');

            if (strlen($digits) >= 3) {
                $query->orWhereLike('phone', '%'.$digits.'%');
            }
        });
    }

    /**
     * Stored in E.164 form (+251911234567), however it was typed.
     *
     * @return Attribute<never, string>
     */
    protected function phone(): Attribute
    {
        return Attribute::set(fn (string $value): string => PhoneNumber::of($value)->e164);
    }

    /**
     * Stored in E.164 form (+251911234567), however it was typed.
     *
     * @return Attribute<never, string|null>
     */
    protected function emergencyContactPhone(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => $value === null ? null : PhoneNumber::of($value)->e164);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'gender' => Gender::class,
            'date_of_birth' => 'date',
            'notification_preferences' => 'array',
            'message_language' => Language::class,
            'erase_requested_at' => 'immutable_datetime',
            'erase_on' => 'immutable_date',
            'erased_at' => 'immutable_datetime',
            'referred_by_member_id' => 'integer',
            'referred_at' => 'immutable_datetime',
        ];
    }
}
