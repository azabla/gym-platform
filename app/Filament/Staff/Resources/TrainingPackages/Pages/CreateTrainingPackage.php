<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\TrainingPackages\Pages;

use App\Domains\Training\Models\TrainingPackage;
use App\Filament\Staff\Resources\TrainingPackages\TrainingPackageResource;
use Filament\Resources\Pages\CreateRecord;

class CreateTrainingPackage extends CreateRecord
{
    protected static string $resource = TrainingPackageResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): TrainingPackage
    {
        return TrainingPackageResource::savePackage(new TrainingPackage, $data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
