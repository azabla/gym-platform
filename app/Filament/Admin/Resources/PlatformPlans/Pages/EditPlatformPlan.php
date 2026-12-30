<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\PlatformPlans\Pages;

use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Filament\Admin\Resources\PlatformPlans\PlatformPlanResource;
use App\Filament\Admin\Support\AdminAccess;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * Changing a plan's name, prices or discounts, and what it includes. Each gym
 * on it pays the new prices from its next invoice (ADR 0045), and has what is
 * added at once; nothing can be taken from a plan with gyms on it (ADR 0081).
 */
class EditPlatformPlan extends EditRecord
{
    protected static string $resource = PlatformPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PlatformPlanResource::retireAction(),
            PlatformPlanResource::offerAgainAction(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $plan = $this->getRecord();

        assert($plan instanceof PlatformPlan);

        return [
            ...$data,
            'monthly_price' => $plan->monthly_price->toDecimal(),
            'extra_branch_price' => $plan->extra_branch_price->toDecimal(),
            'most_sms' => $plan->nextSmsLimit()['most'] ?? $plan->limitOf(Limit::Sms),
        ];
    }

    /**
     * @param  PlatformPlan  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): PlatformPlan
    {
        try {
            $record->change(PlatformPlanResource::fieldsFrom($data), PlatformPlanResource::featuresFrom($data), PlatformPlanResource::limitsFrom($data), AdminAccess::admin());
        } catch (BillingRefused $refused) {
            Notification::make()->danger()->title($refused->getMessage())->persistent()->send();
            $this->halt();
        }

        return $record;
    }

    protected function getRedirectUrl(): string
    {
        return PlatformPlanResource::getUrl('index');
    }
}
