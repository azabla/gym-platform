<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Enums\Gender;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Organizations\Models\Branch;
use App\Filament\Staff\Resources\Members\MemberResource;

/**
 * Between the Members list's filters and an audience's rules (ADR 0065):
 * saving the filters set as an audience, opening an audience in the list,
 * and saying what an audience holds in words. The filter keys are the
 * list's own, which links already use.
 */
final class AudienceFilters
{
    /**
     * The rules the list's filters set, from its tableFilters state.
     *
     * @param  array<string, mixed>|null  $filters
     */
    public static function rulesFrom(?array $filters): AudienceRules
    {
        $value = fn (string $filter): mixed => is_array($filters[$filter] ?? null) ? ($filters[$filter]['value'] ?? null) : null;
        $field = fn (string $filter, string $field): mixed => is_array($filters[$filter] ?? null) ? ($filters[$filter][$field] ?? null) : null;
        $on = fn (string $filter): bool => (bool) $field($filter, 'isActive');

        return AudienceRules::fromArray([
            'home_branch_id' => $value('home_branch_id'),
            'membership_today' => $value('membership_today'),
            'discount_group_id' => $value('discount_group'),
            'gender' => $value('gender'),
            'registered_from' => $field('registered', 'from'),
            'registered_to' => $field('registered', 'to'),
            'owes' => $on('owes'),
            'to_win_back' => $on('lapsed'),
            'missed_classes' => $on('missed_classes'),
            'sent_by_a_member' => $on('sent_by_a_member'),
            'late_with_a_part' => $on('late_with_a_part'),
        ]);
    }

    /**
     * The list's filters for the rules, as its URL takes them.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function filtersFor(AudienceRules $rules): array
    {
        return array_filter([
            'home_branch_id' => $rules->homeBranchId !== null ? ['value' => $rules->homeBranchId] : null,
            'membership_today' => $rules->membershipToday !== null ? ['value' => $rules->membershipToday] : null,
            'discount_group' => $rules->discountGroupId !== null ? ['value' => $rules->discountGroupId] : null,
            'gender' => $rules->gender !== null ? ['value' => $rules->gender] : null,
            'registered' => $rules->registeredFrom !== null || $rules->registeredTo !== null ? ['from' => $rules->registeredFrom, 'to' => $rules->registeredTo] : null,
            'owes' => $rules->owes ? ['isActive' => true] : null,
            'lapsed' => $rules->toWinBack ? ['isActive' => true] : null,
            'missed_classes' => $rules->missedClasses ? ['isActive' => true] : null,
            'sent_by_a_member' => $rules->sentByAMember ? ['isActive' => true] : null,
            'late_with_a_part' => $rules->lateWithAPart ? ['isActive' => true] : null,
        ]);
    }

    /**
     * The Members list with the audience's filters set.
     */
    public static function membersUrl(AudienceRules $rules): string
    {
        return MemberResource::getUrl('index', ['filters' => self::filtersFor($rules)]);
    }

    /**
     * What the rules hold, in the list's own words, one phrase each.
     *
     * @return list<string>
     */
    public static function describe(AudienceRules $rules): array
    {
        return array_values(array_filter([
            $rules->homeBranchId !== null ? __('Home branch').': '.self::nameOf(Branch::query()->find($rules->homeBranchId)) : null,
            $rules->membershipToday !== null ? self::membershipTodayOptions()[$rules->membershipToday] : null,
            $rules->discountGroupId !== null ? __('Discount group').': '.self::nameOf(DiscountGroup::query()->find($rules->discountGroupId)) : null,
            $rules->gender !== null ? Badges::label(Gender::tryFrom($rules->gender)) : null,
            $rules->registeredFrom !== null ? __(':label from :date', ['label' => __('Registered'), 'date' => Dates::short($rules->registeredFrom)]) : null,
            $rules->registeredTo !== null ? __(':label to :date', ['label' => __('Registered'), 'date' => Dates::short($rules->registeredTo)]) : null,
            $rules->owes ? __('Owes money') : null,
            $rules->toWinBack ? __('To win back') : null,
            $rules->missedClasses ? __('Missed classes') : null,
            $rules->sentByAMember ? __('Sent by a member') : null,
            $rules->lateWithAPart ? __('Late with a part') : null,
        ]));
    }

    /**
     * The Membership today choices, as the Members list words them.
     *
     * @return array<string, string>
     */
    public static function membershipTodayOptions(): array
    {
        return [
            'active' => __('Has a valid membership'),
            'ending' => __('Ending in the next 7 days'),
            'expired' => __('Expired, nothing since'),
            'never' => __('Never had one'),
        ];
    }

    /**
     * A branch's or group's name, or a dash when it is gone.
     */
    private static function nameOf(Branch|DiscountGroup|null $model): string
    {
        return $model === null ? '—' : (string) $model->name;
    }
}
