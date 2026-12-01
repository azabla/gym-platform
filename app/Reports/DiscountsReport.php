<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What was sold below its list price in the period, at the desk or in the
 * app: memberships of members whose home branch is one of the branches, and
 * training and class passes sold at them (ADR 0058). For each, what the
 * discount took off and where it came from: a discount typed at the desk, a
 * promo code (ADR 0030), with its offer when it has one (ADR 0062), or a
 * discount group (ADR 0032).
 */
final class DiscountsReport extends Report
{
    public function __construct(private readonly ReportPeriod $period) {}

    public function name(): string
    {
        return 'discounts';
    }

    public function headings(): array
    {
        return [
            'Sold on', 'Member', 'Phone', 'Home branch', 'Sold', 'Name', 'List price', 'Price', 'Amount off', 'Currency',
            'Source', 'Code, group or reason', 'Sold by', 'Sold in the app',
        ];
    }

    public function rows(): iterable
    {
        $sales = $this->sales();
        $codes = PromoCode::query()->withTrashed()->whereKey($sales->pluck('promo_code_id')->filter()->unique()->all())->get(['id', 'code', 'offer'])
            ->mapWithKeys(fn (PromoCode $code): array => [$code->id => $code->offer === null ? $code->code : "{$code->code} ({$code->offer})"]);
        $groups = DiscountGroup::query()->withTrashed()->whereKey($sales->pluck('discount_group_id')->filter()->unique()->all())->pluck('name', 'id');

        foreach ($sales as $sale) {
            yield [
                $this->day($sale['sold_at']?->setTimezone($this->period->gym->timezone)),
                $sale['member'],
                $sale['phone'],
                $sale['home_branch'],
                $sale['kind'],
                $sale['name'],
                $sale['list_price']->toDecimal(),
                $sale['price']->toDecimal(),
                $sale['list_price']->subtract($sale['price'])->toDecimal(),
                $sale['price']->currency->value,
                ...match (true) {
                    $sale['promo_code_id'] !== null => ['Promo code', (string) ($codes[$sale['promo_code_id']] ?? '')],
                    $sale['discount_group_id'] !== null => ['Discount group', (string) ($groups[$sale['discount_group_id']] ?? '')],
                    default => ['Typed', (string) $sale['reason']],
                },
                $sale['sold_by'],
                $sale['in_app'] ? 'Yes' : 'No',
            ];
        }
    }

    protected function gym(): Organization
    {
        return $this->period->gym;
    }

    protected function describeDays(): string
    {
        return $this->period->describe();
    }

    /**
     * Every sale below list price in the period, oldest first.
     *
     * @return Collection<int, array{sold_at: Carbon|null, member: string, phone: string, home_branch: string, kind: string, name: string, list_price: Money, price: Money, promo_code_id: int|null, discount_group_id: int|null, reason: string|null, sold_by: string, in_app: bool}>
     */
    private function sales(): Collection
    {
        $memberships = $this->discounted(Membership::query())
            ->ofMembersAtAnyOf($this->period->branchIds)
            ->with(['member.homeBranch', 'plan', 'soldBy.user'])
            ->get()
            ->map(fn (Membership $membership): array => [
                'sold_at' => $membership->created_at,
                'member' => (string) $membership->member?->full_name,
                'phone' => (string) $membership->member?->phone,
                'home_branch' => (string) $membership->member?->homeBranch?->name,
                'kind' => 'Membership',
                'name' => (string) $membership->plan?->name,
                'list_price' => $membership->list_price,
                'price' => $membership->price,
                'promo_code_id' => $membership->promo_code_id,
                'discount_group_id' => $membership->discount_group_id,
                'reason' => $membership->discount_reason,
                'sold_by' => (string) $membership->soldBy?->user?->name,
                'in_app' => (bool) $membership->sold_in_app,
            ]);

        $training = $this->discounted(TrainingPack::query())
            ->when($this->period->branchIds !== null, fn (Builder $query) => $query->whereIn('branch_id', $this->period->branchIds))
            ->with(['member.homeBranch', 'package', 'soldBy.user'])
            ->get()
            ->map(fn (TrainingPack $pack): array => [
                'sold_at' => $pack->created_at,
                'member' => (string) $pack->member?->full_name,
                'phone' => (string) $pack->member?->phone,
                'home_branch' => (string) $pack->member?->homeBranch?->name,
                'kind' => 'Training',
                'name' => (string) $pack->package?->name,
                'list_price' => $pack->list_price,
                'price' => $pack->price,
                'promo_code_id' => $pack->promo_code_id,
                'discount_group_id' => $pack->discount_group_id,
                'reason' => $pack->discount_reason,
                'sold_by' => (string) $pack->soldBy?->user?->name,
                'in_app' => (bool) $pack->sold_in_app,
            ]);

        $passes = $this->discounted(ClassPass::query())
            ->when($this->period->branchIds !== null, fn (Builder $query) => $query->whereIn('branch_id', $this->period->branchIds))
            ->with(['member.homeBranch', 'passType', 'soldBy.user'])
            ->get()
            ->map(fn (ClassPass $pass): array => [
                'sold_at' => $pass->created_at,
                'member' => (string) $pass->member?->full_name,
                'phone' => (string) $pass->member?->phone,
                'home_branch' => (string) $pass->member?->homeBranch?->name,
                'kind' => 'Class pass',
                'name' => $pass->typeName(),
                'list_price' => $pass->list_price,
                'price' => $pass->price,
                'promo_code_id' => $pass->promo_code_id,
                'discount_group_id' => $pass->discount_group_id,
                'reason' => $pass->discount_reason,
                'sold_by' => (string) $pass->soldBy?->user?->name,
                'in_app' => (bool) $pass->sold_in_app,
            ]);

        return $memberships->toBase()->concat($training)->concat($passes)
            ->sortBy(fn (array $sale): int => $sale['sold_at']?->getTimestamp() ?? 0)
            ->values();
    }

    /**
     * Sold in the period below list price.
     *
     * @template TModel of Membership|TrainingPack|ClassPass
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function discounted(Builder $query): Builder
    {
        return $query
            ->where('created_at', '>=', $this->period->startsAt())
            ->where('created_at', '<', $this->period->endsBefore())
            ->whereColumn('price_minor', '<', 'list_price_minor')
            ->orderBy('created_at')
            ->orderBy('id');
    }
}
