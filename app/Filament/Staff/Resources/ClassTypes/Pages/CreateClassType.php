<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassTypes\Pages;

use App\Domains\Classes\Models\ClassType;
use App\Filament\Staff\Resources\ClassTypes\ClassTypeResource;
use Filament\Resources\Pages\CreateRecord;

class CreateClassType extends CreateRecord
{
    protected static string $resource = ClassTypeResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): ClassType
    {
        return ClassTypeResource::saveClassType(new ClassType, $data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
