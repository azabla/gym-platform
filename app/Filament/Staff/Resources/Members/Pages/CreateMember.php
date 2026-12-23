<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Members\Pages;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Referrals\Referrals;
use App\Filament\Staff\Resources\Members\MemberResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\DB;

class CreateMember extends CreateRecord
{
    protected static string $resource = MemberResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Member
    {
        return DB::transaction(function () use ($data): Member {
            $member = MemberResource::fillMember(new Member, $data);

            if (filled($data['referred_by_member_id'] ?? null)) {
                Referrals::recordFor($member, Member::query()->findOrFail((int) $data['referred_by_member_id']));
            } else {
                Referrals::recordFromTheirLead($member);
            }

            return $member;
        });
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
