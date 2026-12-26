<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Branches\Pages;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Packages\Limit;
use App\Filament\Staff\Resources\Branches\BranchResource;
use App\Filament\Staff\Support\PlanLimits;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

class ListBranches extends ListRecords
{
    protected static string $resource = BranchResource::class;

    /**
     * Why no more can be added, once the gym's platform plan allows no more.
     */
    public function getSubheading(): ?string
    {
        return Gate::allows('create', Branch::class) ? PlanLimits::refusal(Limit::Branches) : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            PlanLimits::on(CreateAction::make()->label(__('Add branch')), Limit::Branches),
        ];
    }
}
