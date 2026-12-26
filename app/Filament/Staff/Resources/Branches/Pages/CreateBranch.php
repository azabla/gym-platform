<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Branches\Pages;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Packages\Limit;
use App\Filament\Staff\Resources\Branches\BranchResource;
use App\Filament\Staff\Support\PlanLimits;
use Filament\Resources\Pages\CreateRecord;

class CreateBranch extends CreateRecord
{
    protected static string $resource = BranchResource::class;

    public function getSubheading(): ?string
    {
        return PlanLimits::refusal(Limit::Branches);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Branch
    {
        PlanLimits::haltWhenFull(Limit::Branches);

        return BranchResource::saveBranch(new Branch, $data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
