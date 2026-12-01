<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassPassTypes\Pages;

use App\Domains\Classes\Models\ClassPassType;
use App\Filament\Staff\Resources\ClassPassTypes\ClassPassTypeResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditClassPassType extends EditRecord
{
    protected static string $resource = ClassPassTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ClassPassTypeResource::archiveAction(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $passType = $this->getRecord();

        assert($passType instanceof ClassPassType);

        return [
            ...$data,
            'price' => $passType->price->toDecimal(),
            'branch_ids' => $passType->limitedToBranchIds() ?? [],
            'class_type_ids' => $passType->limitedToClassTypeIds() ?? [],
        ];
    }

    /**
     * @param  ClassPassType  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): ClassPassType
    {
        return ClassPassTypeResource::savePassType($record, $data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
