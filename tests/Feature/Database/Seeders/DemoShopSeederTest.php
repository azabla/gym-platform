<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Organizations\Models\Organization;
use Database\Seeders\DemoInvoicesSeeder;
use Database\Seeders\DemoShopSeeder;
use Illuminate\Support\Facades\Notification;

it('keeps products with stock at Main, a walk-in\'s sale, a member\'s sale on an invoice and a short count, adds nothing when run again, and tells no member', function () {
    $this->seed();
    Notification::fake();
    $this->seed(DemoInvoicesSeeder::class);
    $this->seed(DemoShopSeeder::class);
    $this->seed(DemoShopSeeder::class);

    $gym = actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $main = $gym->branches()->where('code', 'MAIN')->sole();
    $water = Product::query()->where('name', 'Water 500 ml')->sole();
    $sales = ShopSale::query()->orderBy('number')->get();

    expect(Product::query()->count())->toBe(4)
        ->and(StockMovement::levelOf($water, $main))->toBe(21)
        ->and($sales)->toHaveCount(2)
        ->and($sales[0]->member_id)->toBeNull()
        ->and(Payment::query()->where('shop_sale_id', $sales[0]->id)->count())->toBe(1)
        ->and($sales[1]->invoice_id)->not->toBeNull()
        ->and(StockMovement::runningLow([$main->id]))->toBe([Product::query()->where('name', 'Gym towel')->sole()->id])
        ->and(ActivityRecord::query()->where('action', ActivityAction::StockCounted)->sole()->flagged)->toBeTrue();

    Notification::assertNothingSent();
});
