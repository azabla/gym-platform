<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingAnnouncements\Pages;

use App\Domains\Announcements\Exceptions\AnnouncementRefused;
use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Members\Models\Audience;
use App\Filament\Staff\Resources\RepeatingAnnouncements\RepeatingAnnouncementResource;
use App\Filament\Staff\Support\RepeatFields;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Change a repeating announcement: its next runs follow, runs already
 * made keep what they say.
 */
class EditRepeatingAnnouncement extends EditRecord
{
    protected static string $resource = RepeatingAnnouncementResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        return $record instanceof RepeatingAnnouncement
            ? [...$data, 'starts_on' => $record->starts_on->toDateString(), 'ends_on' => $record->ends_on?->toDateString()]
            : $data;
    }

    /**
     * @param  RepeatingAnnouncement  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): RepeatingAnnouncement
    {
        try {
            $record->change([
                'audience' => Audience::query()->withTrashed()->findOrFail((int) $data['audience_id']),
                'title' => (string) $data['title'],
                'body' => (string) $data['body'],
                'repetition' => RepeatFields::repetitionIn($data),
            ]);
        } catch (AnnouncementRefused $refusal) {
            throw ValidationException::withMessages(['data.'.$refusal->field => $refusal->getMessage()]);
        } catch (InvalidArgumentException $invalid) {
            throw ValidationException::withMessages(['data.day' => $invalid->getMessage()]);
        }

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [RepeatingAnnouncementResource::stopAction()];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
