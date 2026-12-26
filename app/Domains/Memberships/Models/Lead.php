<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Models;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\LeadNoteKind;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Enums\LeadStatus;
use App\Domains\Memberships\Events\LeadSignedUp;
use App\Domains\Memberships\Exceptions\LeadRefused;
use App\Domains\Memberships\Exceptions\ReferralRefused;
use App\Domains\Memberships\Policies\LeadPolicy;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Carbon\CarbonImmutable;
use Database\Factories\LeadFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Someone who asked about joining the gym (ADR 0075): who they are, where
 * they came from, the branch they want, who follows them up and when, and
 * where they stand, from new to joined or lost, with a history of calls,
 * texts, visits and notes. One open lead a phone in a gym: asking again adds
 * to the open one, and a lost lead who asks again is reopened.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $branch_id
 * @property string $full_name
 * @property string $phone
 * @property string|null $email
 * @property LeadSource $source
 * @property string|null $interest
 * @property LeadStatus $status
 * @property CarbonImmutable|null $next_follow_up_on
 * @property int|null $assigned_staff_id
 * @property int|null $added_by_staff_id
 * @property int|null $member_id
 * @property CarbonImmutable|null $trial_started_at
 * @property CarbonImmutable|null $joined_at
 * @property CarbonImmutable|null $lost_at
 * @property string|null $lost_reason
 * @property CarbonImmutable $last_activity_at
 * @property Carbon|null $created_at
 */
#[UseFactory(LeadFactory::class)]
#[UsePolicy(LeadPolicy::class)]
class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use BelongsToOrganization, HasFactory, Notifiable;

    /** The roles that work with leads. */
    public const ROLES = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist];

    /** Leads that never joined are erased this many months after their last activity. */
    public const KEPT_MONTHS = 12;

    /**
     * The same defaults as the database columns.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'new',
    ];

    /**
     * Add someone who asked about joining. By staff, at a branch they work
     * at or none; with no staff, from the gym's online form. If the phone
     * has an open lead, what they asked is added to it instead, and a lost
     * lead is reopened, so the same person is never followed up twice. The
     * member who sent them is kept, the first one if there are two (ADR 0076).
     *
     * @throws LeadRefused
     * @throws ReferralRefused
     */
    public static function add(
        string $fullName,
        PhoneNumber $phone,
        LeadSource $source,
        ?Branch $branch,
        ?Staff $addedBy,
        ?string $email = null,
        ?string $interest = null,
        ?CarbonImmutable $followUpOn = null,
        ?Staff $assignedTo = null,
        ?Member $referredBy = null,
    ): self {
        $gym = self::gymOf($branch, $addedBy);
        $member = Member::query()->where('organization_id', $gym->id)->where('phone', $phone->e164)->first();

        $refusal = match (true) {
            $addedBy !== null && $branch !== null && ! $addedBy->worksAt($branch) => LeadRefused::notAtBranch(),
            $member !== null && self::hasMembershipNow($member, $gym->today()) => LeadRefused::alreadyAMember($member->full_name),
            $followUpOn !== null && $followUpOn->lessThan($gym->today()) => LeadRefused::followUpPassed(),
            $assignedTo !== null && ! self::mayFollowUp($assignedTo, $branch) => LeadRefused::cannotFollowUp(),
            default => $referredBy === null ? null : Referrals::refusalToSend($phone->e164, $referredBy),
        };

        if ($refusal !== null) {
            throw $refusal;
        }

        return DB::transaction(function () use ($fullName, $phone, $source, $branch, $addedBy, $email, $interest, $followUpOn, $assignedTo, $referredBy, $gym): self {
            $existing = self::query()
                ->where('organization_id', $gym->id)
                ->where('phone', $phone->e164)
                ->whereIn('status', [...array_map(fn (LeadStatus $status): string => $status->value, LeadStatus::open()), LeadStatus::Lost->value])
                ->orderByRaw("status = 'lost'")
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $askedAgain = trim(__('Asked again: :how', ['how' => __($source->label())]).(blank($interest) ? '' : '. '.trim((string) $interest)));

            if ($existing !== null && $existing->status === LeadStatus::Lost) {
                $existing->reopen($addedBy);
            }

            if ($existing !== null) {
                $existing->forceFill([
                    'next_follow_up_on' => $followUpOn?->toDateString() ?? $existing->next_follow_up_on?->toDateString() ?? ($addedBy === null ? $gym->today()->toDateString() : null),
                    'assigned_staff_id' => $assignedTo->id ?? $existing->assigned_staff_id,
                    'branch_id' => $existing->branch_id ?? $branch?->id,
                    'referred_by_member_id' => $existing->referred_by_member_id ?? $referredBy?->id,
                    'email' => $existing->email ?? (blank($email) ? null : trim((string) $email)),
                ]);
                $existing->note($source === LeadSource::OnlineForm ? LeadNoteKind::SignedUp : LeadNoteKind::Note, $askedAgain, $addedBy);

                if ($source === LeadSource::OnlineForm) {
                    LeadSignedUp::dispatch($existing);
                }

                return $existing;
            }

            $lead = new self;
            $lead->forceFill([
                'organization_id' => $gym->id,
                'branch_id' => $branch?->id,
                'full_name' => trim($fullName),
                'phone' => $phone->e164,
                'email' => blank($email) ? null : trim((string) $email),
                'source' => $source,
                'interest' => blank($interest) ? null : trim((string) $interest),
                'status' => LeadStatus::New,
                'next_follow_up_on' => $followUpOn?->toDateString() ?? ($addedBy === null ? $gym->today()->toDateString() : null),
                'assigned_staff_id' => $assignedTo?->id,
                'referred_by_member_id' => $referredBy?->id,
                'added_by_staff_id' => $addedBy?->id,
                'last_activity_at' => CarbonImmutable::now(),
            ])->save();

            if ($source === LeadSource::OnlineForm) {
                $lead->note(LeadNoteKind::SignedUp, blank($interest) ? __('Signed up online.') : trim((string) $interest), null);
                LeadSignedUp::dispatch($lead);
            }

            return $lead;
        });
    }

    /**
     * Log a call, visit or note, and the next day to follow up, if any. A
     * call or a visit means the lead was spoken to: a new lead becomes
     * contacted.
     *
     * @throws LeadRefused
     */
    public function logNote(LeadNoteKind $kind, string $body, Staff $by, ?CarbonImmutable $followUpOn = null): LeadNote
    {
        $this->refuseUnlessOpen();

        if ($followUpOn !== null && $followUpOn->lessThan($this->gym()->today())) {
            throw LeadRefused::followUpPassed();
        }

        return DB::transaction(function () use ($kind, $body, $by, $followUpOn): LeadNote {
            if ($this->status === LeadStatus::New && in_array($kind, [LeadNoteKind::Call, LeadNoteKind::Sms, LeadNoteKind::Visit], true)) {
                $this->status = LeadStatus::Contacted;
            }

            if ($followUpOn !== null) {
                $this->next_follow_up_on = $followUpOn;
            }

            return $this->note($kind, $body, $by);
        });
    }

    /**
     * Set or clear the next day to follow the lead up.
     *
     * @throws LeadRefused
     */
    public function followUpOn(?CarbonImmutable $day): void
    {
        $this->refuseUnlessOpen();

        if ($day !== null && $day->lessThan($this->gym()->today())) {
            throw LeadRefused::followUpPassed();
        }

        $this->forceFill(['next_follow_up_on' => $day?->toDateString(), 'last_activity_at' => CarbonImmutable::now()])->save();
    }

    /**
     * Give the lead to a staff member to follow up, or to nobody.
     *
     * @throws LeadRefused
     */
    public function assignTo(?Staff $staff): void
    {
        $this->refuseUnlessOpen();

        if ($staff !== null && ! self::mayFollowUp($staff, $this->branch)) {
            throw LeadRefused::cannotFollowUp();
        }

        $this->forceFill(['assigned_staff_id' => $staff?->id, 'last_activity_at' => CarbonImmutable::now()])->save();
    }

    /**
     * The lead won't join, for the reason given. Nothing more is followed up.
     *
     * @throws LeadRefused
     */
    public function lose(string $reason, Staff $by): void
    {
        $this->refuseUnlessOpen();

        DB::transaction(function () use ($reason, $by): void {
            $this->forceFill([
                'status' => LeadStatus::Lost,
                'lost_at' => CarbonImmutable::now(),
                'lost_reason' => trim($reason),
                'next_follow_up_on' => null,
            ]);
            $this->note(LeadNoteKind::Lost, trim($reason), $by);
        });
    }

    /**
     * Follow a lost lead up again: back to contacted, or new if they never
     * were, while no other lead with the phone is open.
     *
     * @throws LeadRefused
     */
    public function reopen(?Staff $by): void
    {
        if ($this->status !== LeadStatus::Lost) {
            throw LeadRefused::notLost();
        }

        $anotherOpen = self::query()->where('organization_id', $this->organization_id)->where('phone', $this->phone)
            ->whereKeyNot($this->id)
            ->whereIn('status', array_map(fn (LeadStatus $status): string => $status->value, LeadStatus::open()))
            ->exists();

        if ($anotherOpen) {
            throw LeadRefused::anotherOpenLead();
        }

        DB::transaction(function () use ($by): void {
            $spokenTo = $this->notes()->whereIn('kind', [LeadNoteKind::Call->value, LeadNoteKind::Sms->value, LeadNoteKind::Visit->value])->exists();
            $this->forceFill([
                'status' => $this->trial_started_at !== null ? LeadStatus::Trial : ($spokenTo ? LeadStatus::Contacted : LeadStatus::New),
                'lost_at' => null,
                'lost_reason' => null,
            ]);
            $this->note(LeadNoteKind::Reopened, __('Reopened.'), $by);
        });
    }

    /**
     * Correct who the lead is, where they came from or what they want. The
     * phone stays: another number is another lead.
     *
     * @throws LeadRefused
     */
    public function changeDetails(Staff $by, string $fullName, ?string $email, LeadSource $source, ?string $interest, ?Branch $branch): void
    {
        if ($branch !== null && $branch->id !== $this->branch_id && ! $by->worksAt($branch)) {
            throw LeadRefused::notAtBranch();
        }

        $this->forceFill([
            'full_name' => trim($fullName),
            'email' => blank($email) ? null : trim((string) $email),
            'source' => $source,
            'interest' => blank($interest) ? null : trim((string) $interest),
            'branch_id' => $branch?->id,
            'last_activity_at' => CarbonImmutable::now(),
        ])->save();
    }

    /**
     * Register the lead as a member with that home branch, or find the
     * member with their phone, and link them. They have joined only once
     * they buy a plan.
     *
     * @throws LeadRefused
     * @throws NotInPackage when the gym's platform plan has no room for another member
     */
    public function register(Staff $by, Branch $homeBranch): Member
    {
        $this->refuseUnlessOpen();

        if (! $by->worksAt($homeBranch)) {
            throw LeadRefused::notAtBranch();
        }

        return DB::transaction(function () use ($homeBranch): Member {
            $member = $this->memberWithTheirPhone();

            if ($member === null) {
                app(Packages::class)->requireRoomFor(Limit::Members);
                $member = new Member;
                $member->fill(['full_name' => $this->full_name, 'phone' => $this->phone, 'email' => $this->email]);
                $member->organization()->associate($this->organization_id);
                $member->homeBranch()->associate($homeBranch);
                $member->save();
            }

            $this->forceFill(['member_id' => $member->id, 'last_activity_at' => CarbonImmutable::now()])->save();
            Referrals::recordFromTheirLead($member);

            return $member;
        });
    }

    /**
     * Give the lead a free trial at the branch: register them as a member,
     * give them the plan for trials from today, so the door and their QR
     * work as for anyone, and mark the lead on trial. One trial a phone,
     * ever.
     *
     * @throws LeadRefused
     */
    public function startTrial(Staff $by, Branch $branch, Plan $plan): Membership
    {
        return DB::transaction(function () use ($by, $branch, $plan): Membership {
            // Two people starting it at once wait for each other here.
            self::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $this->refresh();

            $today = $this->gym()->today();
            $member = $this->memberWithTheirPhone();

            $refusal = match (true) {
                ! $this->isOpen() => LeadRefused::closed(),
                ! $by->worksAt($branch) => LeadRefused::notAtBranch(),
                ! $plan->for_trials || ! Plan::query()->validAt($branch->id)->whereKey($plan->id)->exists() => LeadRefused::noTrialPlan(),
                self::hadATrial($this->organization_id, $this->phone) => LeadRefused::trialAlreadyHad(),
                $member !== null && self::hasMembershipNow($member, $today) => LeadRefused::alreadyAMember($member->full_name),
                default => null,
            };

            if ($refusal !== null) {
                throw $refusal;
            }

            $membership = Membership::sell($this->register($by, $branch), $plan, $today, $by);

            $this->forceFill([
                'status' => LeadStatus::Trial,
                'trial_started_at' => CarbonImmutable::now(),
                'branch_id' => $this->branch_id ?? $branch->id,
            ]);
            $this->note(LeadNoteKind::Trial, __(':plan at :branch.', ['plan' => $plan->name, 'branch' => $branch->name]), $by);

            return $membership;
        });
    }

    /**
     * Whether anyone with the phone had a free trial at the gym: a lead's,
     * or a membership of a plan for trials.
     */
    public static function hadATrial(int $organizationId, string $phone): bool
    {
        return self::query()->where('organization_id', $organizationId)->where('phone', $phone)->whereNotNull('trial_started_at')->exists()
            || Membership::query()
                ->where('organization_id', $organizationId)
                ->whereHas('member', fn (Builder $query) => $query->withTrashed()->where('phone', $phone))
                ->whereHas('plan', fn (Builder $query) => $query->withTrashed()->where('for_trials', true))
                ->exists();
    }

    /**
     * The member got a membership that isn't a trial: their latest lead not
     * joined yet, by the member or their phone, has joined, lost or not.
     * Called inside the membership's own transaction.
     */
    public static function joinedWith(Membership $membership, Member $member): void
    {
        Referrals::recordWithTheirFirstPlan($member, $membership);

        $lead = self::query()
            ->where('organization_id', $member->organization_id)
            ->where(fn (Builder $query) => $query->where('member_id', $member->id)->orWhere('phone', (string) $member->getAttribute('phone')))
            ->where('status', '<>', LeadStatus::Joined->value)
            ->orderByRaw("status = 'lost'")
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if ($lead === null) {
            return;
        }

        $lead->forceFill([
            'status' => LeadStatus::Joined,
            'joined_at' => CarbonImmutable::now(),
            'member_id' => $member->id,
            'lost_at' => null,
            'lost_reason' => null,
            'next_follow_up_on' => null,
        ]);
        $lead->note(LeadNoteKind::Joined, __('Bought :plan.', ['plan' => $membership->plan->name ?? '']), $membership->soldBy);
    }

    /**
     * Whether the staff member can be given leads at the branch: an owner,
     * or a manager or receptionist who works there (anywhere for no branch).
     */
    public static function mayFollowUp(Staff $staff, ?Branch $branch): bool
    {
        return in_array($staff->role, self::ROLES, true)
            && $staff->deleted_at === null
            && ($branch === null || $staff->worksAt($branch));
    }

    /**
     * A text to the lead goes to their phone.
     */
    public function routeNotificationForSms(): PhoneNumber
    {
        return PhoneNumber::of($this->phone);
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    /**
     * Leads the staff member works with: all for staff at every branch,
     * otherwise those at their branches and those with no branch.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $query->atAnyOf($staff->limitedToBranchIds());
    }

    /**
     * Leads at any of the branches, null for all, with those who named no
     * branch: they may still want one of these.
     *
     * @param  Builder<self>  $query
     * @param  list<int>|null  $branchIds
     */
    #[Scope]
    protected function atAnyOf(Builder $query, ?array $branchIds): void
    {
        if ($branchIds !== null) {
            $query->where(fn (Builder $query) => $query->whereNull('branch_id')->orWhereIn('branch_id', $branchIds));
        }
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereIn('status', array_map(fn (LeadStatus $status): string => $status->value, LeadStatus::open()));
    }

    /**
     * Open leads to follow up on the day or before.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function dueBy(Builder $query, CarbonImmutable $day): void
    {
        $query->open()->whereNotNull('next_follow_up_on')->where('next_follow_up_on', '<=', $day->toDateString());
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'assigned_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'added_by_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /**
     * The member who sent them, if any (ADR 0076).
     *
     * @return BelongsTo<Member, $this>
     */
    public function referredBy(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'referred_by_member_id')->withTrashed();
    }

    /** @return HasMany<LeadNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(LeadNote::class);
    }

    /**
     * Add to the history and save the lead with it, as its latest activity.
     */
    public function note(LeadNoteKind $kind, string $body, ?Staff $by): LeadNote
    {
        $this->last_activity_at = CarbonImmutable::now();
        $this->save();

        $note = new LeadNote;
        $note->forceFill([
            'organization_id' => $this->organization_id,
            'lead_id' => $this->id,
            'kind' => $kind,
            'body' => mb_substr(trim($body), 0, 1000),
            'staff_id' => $by?->id,
            'created_at' => CarbonImmutable::now(),
        ])->save();

        return $note;
    }

    /**
     * Whether the member has a membership, not cancelled, on the day.
     */
    public static function hasMembershipNow(Member $member, CarbonImmutable $today): bool
    {
        return Membership::query()->where('member_id', $member->id)->notCancelled()->overlapping($today, $today)->exists();
    }

    /**
     * @throws LeadRefused
     */
    private function refuseUnlessOpen(): void
    {
        if (! $this->isOpen()) {
            throw LeadRefused::closed();
        }
    }

    private function memberWithTheirPhone(): ?Member
    {
        return Member::query()->where('organization_id', $this->organization_id)->where('phone', $this->phone)->first();
    }

    private function gym(): Organization
    {
        return Organization::query()->findOrFail($this->organization_id);
    }

    private static function gymOf(?Branch $branch, ?Staff $addedBy): Organization
    {
        $organizationId = $branch->organization_id ?? $addedBy->organization_id ?? app(CurrentOrganization::class)->id();

        return Organization::query()->findOrFail($organizationId);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => LeadSource::class,
            'status' => LeadStatus::class,
            'next_follow_up_on' => 'immutable_date',
            'trial_started_at' => 'immutable_datetime',
            'joined_at' => 'immutable_datetime',
            'lost_at' => 'immutable_datetime',
            'last_activity_at' => 'immutable_datetime',
        ];
    }
}
