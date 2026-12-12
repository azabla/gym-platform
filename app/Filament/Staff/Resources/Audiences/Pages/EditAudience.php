<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Audiences\Pages;

use App\Domains\Members\Models\Audience;
use App\Filament\Staff\Resources\Audiences\AudienceResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Rename an audience or change the filters that find its members.
 */
class EditAudience extends EditRecord
{
    protected static string $resource = AudienceResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        return $record instanceof Audience ? ['name' => $record->name, ...$record->audienceRules()->toArray()] : $data;
    }

    /**
     * @param  Audience  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Audience
    {
        $rules = AudienceResource::rulesIn($data);

        if ($rules->isEmpty()) {
            throw ValidationException::withMessages(['data.home_branch_id' => __('Set at least one filter first.')]);
        }

        $record->change((string) $data['name'], $rules);

        return $record;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
