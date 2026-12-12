<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Announcements\Pages;

use App\Audiences\AudienceMembers;
use App\Domains\Announcements\Models\Announcement;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Resources\Announcements\AnnouncementResource;
use App\Jobs\SendAnnouncement;
use Filament\Resources\Pages\CreateRecord;

/**
 * Post an announcement, as the API does: now, or at the time chosen.
 */
class CreateAnnouncement extends CreateRecord
{
    protected static string $resource = AnnouncementResource::class;

    private int $audienceCount = 0;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Announcement
    {
        $staff = app(CurrentStaff::class)->get();
        $audience = AnnouncementResource::audienceIn($data);
        $branch = $audience === null ? AnnouncementResource::branchIn($data) : null;
        $sendAt = ($data['send_now'] ?? false) ? null : AnnouncementResource::sendAtIn($data);
        $refusal = Announcement::refusalToPost($staff, $branch, $sendAt, $audience);

        if ($refusal !== null) {
            throw AnnouncementResource::refusalOnTheForm($refusal);
        }

        $announcement = Announcement::post(
            postedBy: $staff,
            title: (string) $data['title'],
            body: (string) $data['body'],
            branch: $branch,
            includeRecentlyExpired: (bool) ($data['include_recently_expired'] ?? false),
            sendAt: $sendAt,
            audience: $audience,
        );
        $this->audienceCount = AudienceMembers::ofAnnouncement($announcement)->count();

        if ($sendAt === null) {
            SendAnnouncement::dispatch($announcement);
        }

        return $announcement;
    }

    protected function getCreatedNotificationTitle(): string
    {
        return trans_choice('{0} It goes to no members.|{1} It goes to 1 member.|[2,*] It goes to :count members.', $this->audienceCount);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
