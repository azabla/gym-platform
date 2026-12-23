<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Exceptions\ReferralRefused;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The member who sent someone, as the staff API takes it for a lead or a
 * member (ADR 0076): their invite code, however it is typed, as
 * referral_code, or their id as referred_by_member_id, never both.
 */
final class WhoSentThem
{
    public const FIELDS = ['referral_code', 'referred_by_member_id'];

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'referral_code' => ['nullable', 'string', 'max:20', 'prohibits:referred_by_member_id'],
            'referred_by_member_id' => ['nullable', 'integer', Rule::exists(Member::class, 'id')
                ->where('organization_id', app(CurrentOrganization::class)->id())
                ->whereNull('deleted_at')],
        ];
    }

    /**
     * Do it with the member named, or null when none is, answering what
     * refer a friend refuses on the field that was sent.
     *
     * @template TResult
     *
     * @param  Closure(?Member): TResult  $do
     * @return TResult
     *
     * @throws ValidationException
     */
    public static function in(Request $request, Closure $do): mixed
    {
        try {
            return $do(match (true) {
                $request->filled('referral_code') => Member::findByReferralCode($request->string('referral_code')->toString()) ?? throw ReferralRefused::unknownCode(),
                $request->filled('referred_by_member_id') => Member::query()->findOrFail($request->integer('referred_by_member_id')),
                default => null,
            });
        } catch (ReferralRefused $refusal) {
            throw ValidationException::withMessages([
                $request->filled('referral_code') ? 'referral_code' : $refusal->field => $refusal->getMessage(),
            ]);
        }
    }
}
