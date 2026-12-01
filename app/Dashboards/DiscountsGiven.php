<?php

declare(strict_types=1);

namespace App\Dashboards;

use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What a gym gave in discounts (ADR 0060): the list price less the price of
 * the memberships, training and class passes sold below list price, by the
 * gym's day sold. Memberships count at the member's home branch, training
 * and passes at the branch they were sold at, as in the Discounts CSV
 * (ADR 0058), so the two always agree.
 */
final class DiscountsGiven
{
    public const SOURCES = ['promo_code', 'discount_group', 'typed'];

    public const KINDS = ['membership', 'training', 'class_pass'];

    /**
     * Given from the first day through the last.
     *
     * @param  list<int>|null  $branchIds
     * @return array{amount: Money, sales: int, by_source: array<string, Money>, by_kind: array<string, Money>}
     */
    public function between(Organization $gym, CarbonImmutable $from, CarbonImmutable $to, ?array $branchIds): array
    {
        return $this->totalOf($this->sums($gym, $from, $to, $branchIds));
    }

    /**
     * Given each month, from the first month through the gym's current one.
     *
     * @param  list<CarbonImmutable>  $months  the first day of each, oldest first
     * @param  list<int>|null  $branchIds
     * @return list<array{month: string, amount: Money, sales: int, by_source: array<string, Money>, by_kind: array<string, Money>}>
     */
    public function byMonth(Organization $gym, array $months, ?array $branchIds): array
    {
        if ($months === []) {
            return [];
        }

        $sums = $this->sums($gym, $months[0], $gym->today(), $branchIds);

        return array_map(function (CarbonImmutable $month) use ($sums): array {
            $key = $month->format('Y-m');

            return ['month' => $key, ...$this->totalOf(array_values(array_filter($sums, fn (array $sum): bool => $sum['month'] === $key)))];
        }, $months);
    }

    /**
     * The promo codes, offers and discount groups that gave the most from
     * the first day through the last, most first. The codes of one offer
     * (ADR 0062) count together under the offer's name, as source "offer".
     *
     * @param  list<int>|null  $branchIds
     * @return list<array{source: string, name: string, amount: Money, sales: int}>
     */
    public function top(Organization $gym, CarbonImmutable $from, CarbonImmutable $to, ?array $branchIds, int $count = 5): array
    {
        $sums = array_values(array_filter($this->sums($gym, $from, $to, $branchIds), fn (array $sum): bool => $sum['source'] !== 'typed'));
        $codeIds = array_values(array_unique(array_map(fn (array $sum): int => (int) $sum['id'], array_filter($sums, fn (array $sum): bool => $sum['source'] === 'promo_code'))));
        $groupIds = array_values(array_unique(array_map(fn (array $sum): int => (int) $sum['id'], array_filter($sums, fn (array $sum): bool => $sum['source'] === 'discount_group'))));
        $codes = PromoCode::query()->acrossOrganizations()->withTrashed()->whereKey($codeIds)->get(['id', 'code', 'offer'])->keyBy('id');
        $groups = DiscountGroup::query()->acrossOrganizations()->withTrashed()->whereKey($groupIds)->pluck('name', 'id');

        /** @var array<string, array{source: string, name: string, amount: Money, sales: int}> $given */
        $given = [];

        foreach ($sums as $sum) {
            $code = $sum['source'] === 'promo_code' ? $codes->get((int) $sum['id']) : null;
            [$source, $name] = match (true) {
                $code instanceof PromoCode && $code->offer !== null => ['offer', $code->offer],
                $code instanceof PromoCode => ['promo_code', $code->code],
                default => ['discount_group', (string) ($groups[(int) $sum['id']] ?? '')],
            };
            $key = $source === 'offer' ? "offer:{$name}" : "{$sum['source']}:{$sum['id']}";

            $given[$key] = [
                'source' => $source,
                'name' => $name,
                'amount' => (isset($given[$key]) ? $given[$key]['amount'] : Money::zero())->add($sum['amount']),
                'sales' => (isset($given[$key]) ? $given[$key]['sales'] : 0) + $sum['sales'],
            ];
        }

        usort($given, fn (array $a, array $b): int => $b['amount']->minor <=> $a['amount']->minor ?: $b['sales'] <=> $a['sales']);

        return array_slice($given, 0, $count);
    }

    /**
     * @param  list<array{month: string, kind: string, source: string, id: int|null, amount: Money, sales: int}>  $sums
     * @return array{amount: Money, sales: int, by_source: array<string, Money>, by_kind: array<string, Money>}
     */
    private function totalOf(array $sums): array
    {
        $bySource = array_fill_keys(self::SOURCES, Money::zero());
        $byKind = array_fill_keys(self::KINDS, Money::zero());
        $amount = Money::zero();
        $sales = 0;

        foreach ($sums as $sum) {
            $amount = $amount->add($sum['amount']);
            $sales += $sum['sales'];
            $bySource[$sum['source']] = $bySource[$sum['source']]->add($sum['amount']);
            $byKind[$sum['kind']] = $byKind[$sum['kind']]->add($sum['amount']);
        }

        return ['amount' => $amount, 'sales' => $sales, 'by_source' => $bySource, 'by_kind' => $byKind];
    }

    /**
     * What was taken off, summed by month, kind and code or group, in one query.
     *
     * @param  list<int>|null  $branchIds
     * @return list<array{month: string, kind: string, source: string, id: int|null, amount: Money, sales: int}>
     */
    private function sums(Organization $gym, CarbonImmutable $from, CarbonImmutable $to, ?array $branchIds): array
    {
        $startsAt = CarbonImmutable::parse($from->toDateString(), $gym->timezone)->utc();
        $endsBefore = CarbonImmutable::parse($to->addDay()->toDateString(), $gym->timezone)->utc();

        $sold = fn (string $table, string $kind): Builder => DB::table($table)
            ->where("{$table}.organization_id", $gym->getKey())
            ->whereColumn("{$table}.price_minor", '<', "{$table}.list_price_minor")
            ->where("{$table}.created_at", '>=', $startsAt)
            ->where("{$table}.created_at", '<', $endsBefore)
            ->selectRaw("to_char({$table}.created_at AT TIME ZONE ?, 'YYYY-MM') AS month, ? AS kind, {$table}.promo_code_id, {$table}.discount_group_id, SUM({$table}.list_price_minor - {$table}.price_minor) AS off_minor, COUNT(*) AS sales", [$gym->timezone, $kind])
            ->groupByRaw('1, 3, 4');

        $memberships = $sold('memberships', 'membership')
            ->when($branchIds !== null, fn (Builder $query): Builder => $query->whereIn('memberships.member_id', DB::table('members')->whereIn('home_branch_id', $branchIds ?? [])->select('id')));
        $training = $sold('training_packs', 'training')
            ->when($branchIds !== null, fn (Builder $query): Builder => $query->whereIn('training_packs.branch_id', $branchIds ?? []));
        $passes = $sold('class_passes', 'class_pass')
            ->when($branchIds !== null, fn (Builder $query): Builder => $query->whereIn('class_passes.branch_id', $branchIds ?? []));

        return $memberships->unionAll($training)->unionAll($passes)->get()
            ->map(fn (object $row): array => [
                'month' => (string) $row->month,
                'kind' => (string) $row->kind,
                'source' => match (true) {
                    $row->promo_code_id !== null => 'promo_code',
                    $row->discount_group_id !== null => 'discount_group',
                    default => 'typed',
                },
                'id' => match (true) {
                    $row->promo_code_id !== null => (int) $row->promo_code_id,
                    $row->discount_group_id !== null => (int) $row->discount_group_id,
                    default => null,
                },
                'amount' => Money::ofMinor((int) $row->off_minor),
                'sales' => (int) $row->sales,
            ])
            ->values()
            ->all();
    }
}
