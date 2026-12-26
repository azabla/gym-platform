<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Staff\Pages;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Limit;
use App\Filament\Staff\Resources\Staff\StaffResource;
use App\Filament\Staff\Support\PlanLimits;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

class ListStaff extends ListRecords
{
    protected static string $resource = StaffResource::class;

    /**
     * Why no more can be added, once the gym's platform plan allows no more.
     */
    public function getSubheading(): ?string
    {
        return Gate::allows('create', Staff::class) ? PlanLimits::refusal(Limit::Staff) : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            PlanLimits::on(CreateAction::make()->label(__('Add staff member')), Limit::Staff),
        ];
    }
}
