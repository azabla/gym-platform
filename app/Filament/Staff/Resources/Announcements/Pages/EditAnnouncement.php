<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Announcements\Pages;

use App\Domains\Announcements\Exceptions\AnnouncementRefused;
use App\Domains\Announcements\Models\Announcement;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Resources\Announcements\AnnouncementResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * Change an announcement that hasn't gone out: what it says, who it goes to,
 * or when, always a time in the future.
 */
class EditAnnouncement extends EditRecord
{
    protected static string $resource = AnnouncementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AnnouncementResource::cancelAction(),
        ];
    }

    /**
     * @param  Announcement  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Announcement
    {
        $audience = AnnouncementResource::audienceIn($data);
        $branch = $audience === null ? AnnouncementResource::branchIn($data) : null;
        $sendAt = AnnouncementResource::sendAtIn($data);
        $refusal = Announcement::refusalToPost(app(CurrentStaff::class)->get(), $branch, $sendAt, $audience);

        if ($refusal !== null) {
            throw AnnouncementResource::refusalOnTheForm($refusal);
        }

        $edited = $record->edit([
            'title' => (string) $data['title'],
            'body' => (string) $data['body'],
            ...($audience === null ? ['branch_id' => $branch?->id] : ['audience_id' => $audience->id]),
            'include_recently_expired' => $audience === null && (bool) ($data['include_recently_expired'] ?? false),
            ...($sendAt === null ? [] : ['send_at' => $sendAt]),
        ]);

        if (! $edited) {
            throw AnnouncementResource::refusalOnTheForm(AnnouncementRefused::alreadyGoneOut());
        }

        return $record;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, 'to_an_audience' => ($data['audience_id'] ?? null) !== null];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
