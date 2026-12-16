<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Activity\Models\ActivityRecord;
use App\Filament\Staff\Resources\Branches\BranchResource;
use App\Filament\Staff\Resources\CashCounts\CashCountResource;
use App\Filament\Staff\Resources\CashHandovers\CashHandoverResource;
use App\Filament\Staff\Resources\Charges\ChargeResource;
use App\Filament\Staff\Resources\ClassPasses\ClassPassResource;
use App\Filament\Staff\Resources\ClassPassTypes\ClassPassTypeResource;
use App\Filament\Staff\Resources\DiscountGroups\DiscountGroupResource;
use App\Filament\Staff\Resources\Expenses\ExpenseResource;
use App\Filament\Staff\Resources\Invoices\InvoiceResource;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\Memberships\MembershipResource;
use App\Filament\Staff\Resources\PaymentLinks\PaymentLinkResource;
use App\Filament\Staff\Resources\Payments\PaymentResource;
use App\Filament\Staff\Resources\Plans\PlanResource;
use App\Filament\Staff\Resources\Products\ProductResource;
use App\Filament\Staff\Resources\PromoCodes\PromoCodeResource;
use App\Filament\Staff\Resources\RepeatingExpenses\RepeatingExpenseResource;
use App\Filament\Staff\Resources\RepeatingInvoices\RepeatingInvoiceResource;
use App\Filament\Staff\Resources\ShopSales\ShopSaleResource;
use App\Filament\Staff\Resources\StockMovements\StockMovementResource;
use App\Filament\Staff\Resources\TrainingPackages\TrainingPackageResource;
use App\Filament\Staff\Resources\TrainingPacks\TrainingPackResource;
use App\Reports\MoneyLogText;

/**
 * A money log record as a line in the staff member's language (written by
 * App\Reports\MoneyLogText, ADR 0069), and the page of what it was about
 * (ADR 0046).
 */
final class ActivityText
{
    public static function of(ActivityRecord $record): string
    {
        return MoneyLogText::of($record);
    }

    /**
     * The page of what the record was about, if staff can open it.
     */
    public static function urlOf(ActivityRecord $record): ?string
    {
        return match ($record->subject_type) {
            'payment' => PaymentResource::getUrl('view', ['record' => $record->subject_id]),
            'payment_link' => PaymentLinkResource::getUrl('view', ['record' => $record->subject_id]),
            'membership' => MembershipResource::getUrl('view', ['record' => $record->subject_id]),
            'member' => MemberResource::getUrl('view', ['record' => $record->subject_id]),
            'plan' => PlanResource::getUrl('edit', ['record' => $record->subject_id]),
            'promo_code' => PromoCodeResource::getUrl('edit', ['record' => $record->subject_id]),
            'discount_group' => DiscountGroupResource::getUrl('edit', ['record' => $record->subject_id]),
            'cash_count' => CashCountResource::getUrl('index'),
            'cash_handover' => CashHandoverResource::getUrl('index'),
            'branch' => BranchResource::getUrl('edit', ['record' => $record->subject_id]),
            'expense' => ExpenseResource::getUrl('view', ['record' => $record->subject_id]),
            'repeating_expense' => RepeatingExpenseResource::getUrl('index'),
            'training_pack' => TrainingPackResource::getUrl('view', ['record' => $record->subject_id]),
            'training_package' => TrainingPackageResource::getUrl('edit', ['record' => $record->subject_id]),
            'class_pass_type' => ClassPassTypeResource::getUrl('edit', ['record' => $record->subject_id]),
            'class_pass' => ClassPassResource::getUrl('view', ['record' => $record->subject_id]),
            'charge' => ChargeResource::getUrl('index'),
            'invoice' => InvoiceResource::getUrl('view', ['record' => $record->subject_id]),
            'product' => ProductResource::getUrl('index'),
            'shop_sale' => ShopSaleResource::getUrl('view', ['record' => $record->subject_id]),
            'stock_movement' => StockMovementResource::getUrl('index'),
            'repeating_invoice' => RepeatingInvoiceResource::getUrl('index', ['filters' => ['status' => ['value' => null]]]),
            default => null,
        };
    }
}
