<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassTypes\Pages;

use App\Domains\Classes\Models\ClassType;
use App\Filament\Staff\Resources\ClassTypes\ClassTypeResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditClassType extends EditRecord
{
    protected static string $resource = ClassTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ClassTypeResource::archiveAction(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $classType = $this->getRecord();

        assert($classType instanceof ClassType);

        return [...$data, 'plan_ids' => array_map('intval', $classType->plans()->pluck('plans.id')->all())];
    }

    /**
     * @param  ClassType  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): ClassType
    {
        return ClassTypeResource::saveClassType($record, $data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
