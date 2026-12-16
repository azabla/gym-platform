<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Exceptions\StockRefused;
use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $this->manager->assignToBranches($this->main);
    $this->water = Product::factory()->for($this->gym)->create(['name' => 'Water 500 ml']);
    $this->bar = Product::factory()->for($this->gym)->create(['name' => 'Protein bar', 'price' => Money::of('120'), 'cost_minor' => null]);
});

it('receives a delivery at a branch and keeps each branch\'s level as the sum of its changes', function () {
    StockMovement::receive($this->manager, $this->main, [
        ['product' => $this->water, 'quantity' => 24],
        ['product' => $this->bar, 'quantity' => 10],
    ], 'From Moha');
    StockMovement::receive($this->manager, $this->main, [['product' => $this->water, 'quantity' => 6]]);

    expect(StockMovement::levelOf($this->water, $this->main))->toBe(30)
        ->and(StockMovement::levelOf($this->water, $this->bole))->toBe(0)
        ->and(StockMovement::levels(null))->toBe([$this->water->id => [$this->main->id => 30], $this->bar->id => [$this->main->id => 10]])
        ->and(StockMovement::levels([$this->bole->id]))->toBe([]);
});

it('records a count\'s difference, logs it and flags a shortfall', function () {
    StockMovement::receive($this->manager, $this->main, [['product' => $this->water, 'quantity' => 24]]);

    $short = StockMovement::count($this->manager, $this->main, $this->water, 21, 'Two broken');
    $asExpected = StockMovement::count($this->manager, $this->main, $this->water, 21);
    $over = StockMovement::count($this->manager, $this->main, $this->water, 22);

    expect([$short->change, $asExpected->change, $over->change])->toBe([-3, 0, 1])
        ->and(StockMovement::levelOf($this->water, $this->main))->toBe(22);

    $logged = ActivityRecord::query()->where('action', ActivityAction::StockCounted)->orderBy('id')->get();
    expect($logged->pluck('flagged')->all())->toBe([true, false, false])
        ->and(MoneyLogText::of($logged[0]))->toBe('Counted 21 Water 500 ml at Main, should have had 24: Two broken');
});

it('logs a product\'s price and cost when added and changed', function () {
    actingAsStaff($this->gym, StaffRole::Owner);
    $chips = Product::query()->create(['name' => 'Chips', 'price' => Money::of('40'), 'cost_minor' => 2500, 'low_stock_at' => 3]);
    $chips->update(['price' => Money::of('45')]);
    $chips->update(['low_stock_at' => 4]);

    $lines = ActivityRecord::query()->where('action', ActivityAction::ProductPriced)->where('subject_id', $chips->id)->orderBy('id')->get()->map(fn (ActivityRecord $record): string => MoneyLogText::of($record))->all();

    expect($lines)->toBe([
        'Chips added at '.Money::of('40')->format().' · costs '.Money::of('25')->format(),
        'Chips price changed from '.Money::of('40')->format().' to '.Money::of('45')->format().' · costs '.Money::of('25')->format(),
    ]);
});

it('refuses a delivery or count at another branch, of nothing, of an archived product or below zero', function (Closure $change, string $refusal) {
    expect(fn () => $change($this))->toThrow(StockRefused::class, $refusal);
    expect(StockMovement::query()->count())->toBe(0);
})->with([
    'another branch' => [fn ($test) => StockMovement::receive($test->manager, $test->bole, [['product' => $test->water, 'quantity' => 5]]), 'Choose a branch you work at.'],
    'nothing' => [fn ($test) => StockMovement::receive($test->manager, $test->main, []), 'Add at least one product and how many came.'],
    'no quantity' => [fn ($test) => StockMovement::receive($test->manager, $test->main, [['product' => $test->water, 'quantity' => 0]]), 'Each quantity is from 1 to 9,999.'],
    'archived' => [function ($test) {
        $test->water->delete();

        return StockMovement::receive($test->manager, $test->main, [['product' => $test->water, 'quantity' => 5]]);
    }, 'Water 500 ml is archived.'],
    'below zero' => [fn ($test) => StockMovement::count($test->manager, $test->main, $test->water, -1), 'A count can\'t be below zero.'],
]);
