<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassPassTypes\Pages;

use App\Domains\Classes\Models\ClassPassType;
use App\Filament\Staff\Resources\ClassPassTypes\ClassPassTypeResource;
use Filament\Resources\Pages\CreateRecord;

class CreateClassPassType extends CreateRecord
{
    protected static string $resource = ClassPassTypeResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): ClassPassType
    {
        return ClassPassTypeResource::savePassType(new ClassPassType, $data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
