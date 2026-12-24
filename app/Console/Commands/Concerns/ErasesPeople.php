<?php

namespace App\Console\Commands\Concerns;

use App\Domains\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Forgetting people, shared by erasing a closed gym (ADR 0048) and erasing
 * one member who asked (ADR 0049). A new table holding a member's personal
 * data must be erased here too.
 */
trait ErasesPeople
{
    /**
     * Erase the members' details and archive them, and what points to them
     * alone: imported rows, QR credentials, inbox messages and notes on their
     * training sessions, invoices and agreements to pay in parts, their
     * measurements and goals, and the lead they were go, and who sent whom is
     * forgotten. Their memberships, training, invoices, payments and visits
     * stay, with no name. Photos are deleted by the caller, as files aren't
     * part of the transaction.
     *
     * @param  list<int>  $memberIds
     */
    protected function eraseMembers(array $memberIds): void
    {
        if ($memberIds === []) {
            return;
        }

        $now = CarbonImmutable::now();

        DB::table('members')->whereIn('id', $memberIds)->update([
            'full_name' => 'Erased member',
            'phone' => DB::raw("'erased:' || id"),
            'email' => null,
            'gender' => null,
            'date_of_birth' => null,
            'emergency_contact_name' => null,
            'emergency_contact_phone' => null,
            'photo_path' => null,
            'notification_preferences' => null,
            'erase_reason' => null,
            // Their invite code stops working, and nobody is known to have sent them (ADR 0076).
            'referral_code' => null,
            'referred_by_member_id' => null,
            'referred_at' => null,
            'erased_at' => $now,
            'deleted_at' => DB::raw('COALESCE(deleted_at, NOW())'),
        ]);
        DB::table('member_import_rows')->whereIn('member_id', $memberIds)->delete();
        DB::table('access_credentials')->whereIn('member_id', $memberIds)->whereNull('revoked_at')->update(['revoked_at' => $now, 'revoked_reason' => 'signed_out']);
        DB::table('notifications')->where('notifiable_type', 'member')->whereIn('notifiable_id', $memberIds)->delete();
        DB::table('training_sessions')->whereIn('member_id', $memberIds)->update(['note' => null]);
        DB::table('invoices')->whereIn('member_id', $memberIds)->update(['note' => null]);
        DB::table('payment_agreements')->whereIn('member_id', $memberIds)->update(['note' => null]);
        // Body measurements are health data: nothing of them is kept (ADR 0074).
        DB::table('progress_goals')->whereIn('member_id', $memberIds)->delete();
        DB::table('measurements')->whereIn('member_id', $memberIds)->delete();
        // Nor are they known to have sent anyone (ADR 0076).
        DB::table('members')->whereIn('referred_by_member_id', $memberIds)->update(['referred_by_member_id' => null, 'referred_at' => null]);
        DB::table('leads')->whereIn('referred_by_member_id', $memberIds)->update(['referred_by_member_id' => null]);
        // The lead they were, and its history (ADR 0075).
        DB::table('leads')->whereIn('member_id', $memberIds)->delete();
    }

    /**
     * Anonymise the users and end their sign-ins.
     *
     * @param  list<int>  $userIds
     */
    protected function eraseUsers(array $userIds): void
    {
        foreach (User::query()->whereKey($userIds)->get() as $user) {
            $user->erase();
        }
    }

    /**
     * Of these staff users and members' phones, the users who aren't platform
     * admins, aren't staff anywhere (or, for a whole gym, anywhere else) and
     * aren't a member at another gym: theirs is this gym's data alone.
     *
     * @param  list<int>  $staffUserIds
     * @param  list<string>  $memberPhones
     * @return list<int>
     */
    protected function usersBelongingNowhereElse(int $gymId, array $staffUserIds, array $memberPhones, bool $wholeGym): array
    {
        if ($staffUserIds === [] && $memberPhones === []) {
            return [];
        }

        return User::query()
            ->where(fn ($query) => $query->whereKey($staffUserIds)->orWhereIn('phone', $memberPhones))
            ->where('is_platform_admin', false)
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('staff')
                ->whereColumn('staff.user_id', 'users.id')
                ->when($wholeGym, fn (Builder $query) => $query->where('staff.organization_id', '<>', $gymId))
                ->whereNull('staff.deleted_at'))
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('members')
                ->whereColumn('members.phone', 'users.phone')
                ->where('members.organization_id', '<>', $gymId)
                ->whereNull('members.deleted_at'))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
}
