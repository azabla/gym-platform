<?php

namespace App\Http\Controllers;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Exceptions\LeadRefused;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Language\Language;
use App\Domains\Shared\PhoneNumber\Exceptions\InvalidPhoneNumber;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Notifications\PromoCodeGiven;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Timebox;
use Illuminate\Validation\Rule;

/**
 * A gym's public sign-up page (ADR 0075), in the gym's language or the one
 * chosen on it. A sign-up becomes a lead the desk follows up. Everyone gets
 * the same answer, in the same time, so nobody can use the page to find out
 * who is a member. A member's link carries their invite code (ADR 0076); the
 * page says a member invited them, never which. A gym whose platform plan
 * doesn't include leads has no page: it says to ask at the gym (ADR 0081).
 */
class JoinController extends Controller
{
    /** Sign-ups allowed from one IP address in an hour. */
    public const SIGN_UPS_AN_HOUR = 5;

    /** How long every sign-up takes to answer, in microseconds. */
    private const ANSWER_MICROSECONDS = 300_000;

    private const LONGEST_INVITE_CODE = 20;

    public function __construct(private CurrentOrganization $currentOrganization, private Packages $packages) {}

    /**
     * The page with the member's invite code on it, for them to share (ADR 0076).
     */
    public static function inviteLinkOf(Member $member, Organization $gym): string
    {
        return route('join', ['gym' => $gym, 'ref' => $member->referral_code]);
    }

    public function show(Request $request, Organization $gym): Response
    {
        $language = $this->languageOf($request, $gym);
        app()->setLocale($language->value);

        if ($gym->isSuspended() || $gym->isClosed()) {
            return response()->view('join.closed', ['gym' => $gym, 'language' => $language, 'why' => __('join.closed', ['gym' => $gym->name])], 403);
        }

        if (! $this->packages->includes(Feature::Leads, $gym)) {
            return response()->view('join.closed', ['gym' => $gym, 'language' => $language, 'why' => __('join.ask_at_the_gym', ['gym' => $gym->name])], 403);
        }

        $inviteCode = $this->inviteCodeIn($request);
        [$terms, $invited] = $this->currentOrganization->run($gym, fn (): array => [
            ['on' => ReferralTerms::of($gym)->areOn(), 'welcome' => ReferralTerms::of($gym)->welcome],
            Member::findByReferralCode($inviteCode) !== null,
        ]);

        return response()->view('join.form', [
            'gym' => $gym,
            'language' => $language,
            'branches' => $this->branchesOf($gym),
            'inviteCode' => $inviteCode,
            'invited' => $invited,
            'asksForACode' => $terms['on'],
            'welcome' => $invited && $terms['on'] && $terms['welcome'] !== null ? PromoCodeGiven::discountOf($terms['welcome']) : null,
        ]);
    }

    public function store(Request $request, Organization $gym, Timebox $timebox): RedirectResponse|Response
    {
        if ($gym->isSuspended() || $gym->isClosed() || ! $this->packages->includes(Feature::Leads, $gym)) {
            return $this->show($request, $gym);
        }

        $language = $this->languageOf($request, $gym);
        app()->setLocale($language->value);
        $inviteCode = $this->inviteCodeIn($request);
        $page = redirect()->route('join', ['gym' => $gym, 'lang' => $language->value, ...($inviteCode === '' ? [] : ['ref' => $inviteCode])]);

        // People don't see this field; programs that fill in every field do.
        if ($request->filled('website')) {
            return $page->with('signed_up', true);
        }

        $branches = $this->branchesOf($gym);
        $validator = Validator::make($request->all(), [
            'full_name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', $this->aPhoneNumber()],
            'branch_id' => ['nullable', Rule::in($branches->modelKeys())],
            'interest' => ['nullable', 'string', 'max:500'],
            'agree' => ['accepted'],
        ], [
            'full_name.*' => __('join.errors.full_name'),
            'phone.*' => __('join.errors.phone'),
            'branch_id.*' => __('join.errors.branch'),
            'interest.*' => __('join.errors.interest'),
            'agree.*' => __('join.errors.agree'),
        ]);

        if ($validator->fails()) {
            return $page->withErrors($validator)->withInput($request->only(['full_name', 'phone', 'branch_id', 'interest', 'agree']));
        }

        $limit = 'join:'.$request->ip();

        if (RateLimiter::tooManyAttempts($limit, self::SIGN_UPS_AN_HOUR)) {
            return $page->withErrors(['form' => __('join.errors.too_many')])->withInput($request->only(['full_name', 'phone', 'branch_id', 'interest', 'agree']));
        }

        RateLimiter::hit($limit, 3600);

        /** @var array{full_name: string, phone: string, branch_id?: int|string|null, interest?: string|null} $answers */
        $answers = $validator->validated();
        $branch = $branches->count() === 1 ? $branches->first() : $branches->find((int) ($answers['branch_id'] ?? 0));

        // What the history keeps is for the staff: in the gym's language, not the visitor's.
        app()->setLocale($gym->messageLanguage()->value);

        $timebox->call(function () use ($gym, $answers, $branch, $inviteCode): void {
            $this->currentOrganization->run($gym, function () use ($answers, $branch, $inviteCode): void {
                $phone = PhoneNumber::of($answers['phone']);
                $this->addLead($answers['full_name'], $phone, $branch, $answers['interest'] ?? null, $this->whoSent($phone, $inviteCode));
            });
        }, self::ANSWER_MICROSECONDS);

        return $page->with('signed_up', true);
    }

    private function addLead(string $fullName, PhoneNumber $phone, ?Branch $branch, ?string $interest, ?Member $sentBy): void
    {
        $add = fn (): Lead => Lead::add($fullName, $phone, LeadSource::OnlineForm, $branch, null, interest: $interest, referredBy: $sentBy);

        try {
            try {
                $add();
            } catch (UniqueConstraintViolationException) {
                // The same phone signed up at the same moment: this one adds to that lead.
                $add();
            }
        } catch (LeadRefused) {
            // Already a member. The page doesn't say so: anyone can type a phone number here.
        }
    }

    /**
     * The member whose invite code it is. A wrong code, or one the person
     * can't use, never stops a sign-up and isn't mentioned: it counts as none.
     */
    private function whoSent(PhoneNumber $phone, string $inviteCode): ?Member
    {
        $member = Member::findByReferralCode($inviteCode);

        return $member === null || Referrals::refusalToSend($phone->e164, $member) !== null ? null : $member;
    }

    /**
     * The invite code from a member's link or typed on the page, or ''.
     */
    private function inviteCodeIn(Request $request): string
    {
        $code = $request->input('ref');

        return is_string($code) ? mb_substr(trim($code), 0, self::LONGEST_INVITE_CODE) : '';
    }

    /**
     * The language picked on the page, or the gym's.
     */
    private function languageOf(Request $request, Organization $gym): Language
    {
        $picked = $request->input('lang');

        return (is_string($picked) ? Language::tryFrom($picked) : null) ?? $gym->messageLanguage();
    }

    /**
     * @return Collection<int, Branch>
     */
    private function branchesOf(Organization $gym): Collection
    {
        return $this->currentOrganization->run($gym, fn (): Collection => Branch::query()->orderBy('name')->get());
    }

    private function aPhoneNumber(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            try {
                PhoneNumber::of(is_string($value) ? $value : '');
            } catch (InvalidPhoneNumber) {
                $fail(__('join.errors.phone'));
            }
        };
    }
}
