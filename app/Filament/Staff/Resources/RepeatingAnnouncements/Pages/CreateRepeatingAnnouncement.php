<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingAnnouncements\Pages;

use App\Domains\Announcements\Exceptions\AnnouncementRefused;
use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Members\Models\Audience;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Resources\RepeatingAnnouncements\RepeatingAnnouncementResource;
use App\Filament\Staff\Support\RepeatFields;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Start an announcement repeating to a saved audience.
 */
class CreateRepeatingAnnouncement extends CreateRecord
{
    protected static string $resource = RepeatingAnnouncementResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): RepeatingAnnouncement
    {
        try {
            return RepeatingAnnouncement::start(
                app(CurrentStaff::class)->get(),
                Audience::query()->withTrashed()->findOrFail((int) $data['audience_id']),
                RepeatFields::repetitionIn($data),
                (string) $data['title'],
                (string) $data['body'],
            );
        } catch (AnnouncementRefused $refusal) {
            throw ValidationException::withMessages(['data.'.$refusal->field => $refusal->getMessage()]);
        } catch (InvalidArgumentException $invalid) {
            throw ValidationException::withMessages(['data.day' => $invalid->getMessage()]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
