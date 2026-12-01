<?php

declare(strict_types=1);

namespace App\Insights;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How offers and promo codes did (ADR 0064): for each offer (its codes
 * together, ADR 0062), each shared code, and the codes given to one member
 * without an offer (together), the codes given, the sales made with them,
 * what came off, what those sales cost and the money taken on them so far.
 * Sales count at branches as in the Discounts CSV: memberships at the
 * member's home branch, training and passes where they were sold.
 */
final class OfferResults
{
    /** The row of codes given to one member without an offer. */
    public const ONE_MEMBER = 'Given to one member';

    /**
     * The offers and codes made in the months covered, newest first.
     *
     * @param  list<int>|null  $branchIds
     * @return list<array{kind: string, name: string, made_on: string, given: int|null, codes_used: int, used: int, discount: Money, sold_for: Money, taken: Money}>
     */
    public function of(Organization $gym, int $months, ?array $branchIds): array
    {
        $months = max(1, $months);
        $since = CarbonImmutable::parse($gym->today()->startOfMonth()->subMonthsNoOverflow($months - 1)->toDateString(), $gym->timezone)->utc();

        $codes = PromoCode::query()->acrossOrganizations()->withTrashed()
            ->where('organization_id', $gym->getKey())
            ->where('created_at', '>=', $since)
            ->with('member')
            ->orderBy('id')
            ->get();
        $sales = $this->salesOf($gym, array_values(array_map('intval', $codes->modelKeys())), $branchIds);

        /** @var array<string, array{kind: string, name: string, made_on: string, given: int|null, codes_used: int, used: int, discount: Money, sold_for: Money, taken: Money}> $rows */
        $rows = [];

        foreach ($codes as $code) {
            [$kind, $name, $key] = match (true) {
                $code->offer !== null => ['offer', $code->offer, "offer:{$code->offer}"],
                $code->member_id !== null => ['one_member', self::ONE_MEMBER, 'one_member'],
                default => ['code', $code->code, "code:{$code->id}"],
            };
            $isTheirs = $code->member_id === null || $branchIds === null || in_array($code->member?->home_branch_id, $branchIds, true);
            $sold = $sales[$code->id] ?? null;

            if (! $isTheirs && $sold === null) {
                continue;
            }

            $row = $rows[$key] ?? [
                'kind' => $kind,
                'name' => $name,
                'made_on' => $code->created_at?->setTimezone($gym->timezone)->toDateString() ?? '',
                'given' => $kind === 'code' ? null : 0,
                'codes_used' => 0,
                'used' => 0,
                'discount' => Money::zero(),
                'sold_for' => Money::zero(),
                'taken' => Money::zero(),
            ];

            if ($row['given'] !== null && $isTheirs) {
                $row['given']++;
            }

            if ($sold !== null) {
                $row['codes_used']++;
                $row['used'] += $sold['used'];
                $row['discount'] = $row['discount']->add($sold['discount']);
                $row['sold_for'] = $row['sold_for']->add($sold['sold_for']);
                $row['taken'] = $row['taken']->add($sold['taken']);
            }

            $rows[$key] = $row;
        }

        $rows = array_values($rows);
        usort($rows, fn (array $a, array $b): int => strcmp($b['made_on'], $a['made_on']) ?: strcmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * For each code, the sales made with it at the branches: how many, what
     * came off, what they cost, and the money taken on them so far.
     *
     * @param  list<int>  $codeIds
     * @param  list<int>|null  $branchIds
     * @return array<int, array{used: int, discount: Money, sold_for: Money, taken: Money}>
     */
    public function salesOf(Organization $gym, array $codeIds, ?array $branchIds): array
    {
        if ($codeIds === []) {
            return [];
        }

        $sold = [];

        foreach (['memberships' => 'membership_id', 'training_packs' => 'training_pack_id', 'class_passes' => 'class_pass_id'] as $table => $paymentColumn) {
            $sales = $this->salesIn($table, $gym, $codeIds, $branchIds);

            foreach ((clone $sales)->groupBy("{$table}.promo_code_id")
                ->selectRaw("{$table}.promo_code_id, COUNT(*) AS used, SUM({$table}.list_price_minor - {$table}.price_minor) AS discount_minor, SUM({$table}.price_minor) AS sold_minor")
                ->get() as $row) {
                $id = (int) $row->promo_code_id;
                $sold[$id] = self::added($sold[$id] ?? null, (int) $row->used, (int) $row->discount_minor, (int) $row->sold_minor, 0);
            }

            foreach (DB::table('payments')
                ->joinSub((clone $sales)->select(["{$table}.id", "{$table}.promo_code_id"]), 'sales', 'sales.id', '=', "payments.{$paymentColumn}")
                ->whereNull('payments.voided_at')
                ->where('payments.method', '<>', PaymentMethod::BroughtIn->value)
                ->groupBy('sales.promo_code_id')
                ->selectRaw('sales.promo_code_id, SUM(CASE WHEN payments.type = ? THEN -payments.amount_minor ELSE payments.amount_minor END) AS taken_minor', [PaymentType::Refund->value])
                ->get() as $row) {
                $id = (int) $row->promo_code_id;
                $sold[$id] = self::added($sold[$id] ?? null, 0, 0, 0, (int) $row->taken_minor);
            }
        }

        return $sold;
    }

    /**
     * The sales in the table made with the codes, at the branches.
     *
     * @param  list<int>  $codeIds
     * @param  list<int>|null  $branchIds
     */
    private function salesIn(string $table, Organization $gym, array $codeIds, ?array $branchIds): Builder
    {
        return DB::table($table)
            ->where("{$table}.organization_id", $gym->getKey())
            ->whereIn("{$table}.promo_code_id", $codeIds)
            ->when($branchIds !== null, fn (Builder $query): Builder => $table === 'memberships'
                ? $query->whereIn('memberships.member_id', DB::table('members')->whereIn('home_branch_id', $branchIds ?? [])->select('id'))
                : $query->whereIn("{$table}.branch_id", $branchIds ?? []));
    }

    /**
     * @param  array{used: int, discount: Money, sold_for: Money, taken: Money}|null  $sold
     * @return array{used: int, discount: Money, sold_for: Money, taken: Money}
     */
    private static function added(?array $sold, int $used, int $discountMinor, int $soldMinor, int $takenMinor): array
    {
        return [
            'used' => ($sold['used'] ?? 0) + $used,
            'discount' => ($sold['discount'] ?? Money::zero())->add(Money::ofMinor($discountMinor)),
            'sold_for' => ($sold['sold_for'] ?? Money::zero())->add(Money::ofMinor($soldMinor)),
            'taken' => ($sold['taken'] ?? Money::zero())->add(Money::ofMinor($takenMinor)),
        ];
    }
}
