<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\TrainingPackages\Pages;

use App\Domains\Training\Models\TrainingPackage;
use App\Filament\Staff\Resources\TrainingPackages\TrainingPackageResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditTrainingPackage extends EditRecord
{
    protected static string $resource = TrainingPackageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            TrainingPackageResource::archiveAction(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $package = $this->getRecord();

        assert($package instanceof TrainingPackage);

        return [
            ...$data,
            'price' => $package->price->toDecimal(),
            'branch_ids' => $package->limitedToBranchIds() ?? [],
        ];
    }

    /**
     * @param  TrainingPackage  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): TrainingPackage
    {
        return TrainingPackageResource::savePackage($record, $data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
