<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Models\ShiftSwap;
use Illuminate\Database\Eloquent\Collection;

/**
 * Who among a gym's staff hears about something, by role and branch (ADR
 * 0027). Trainers hear only of their own work, and archived staff are left
 * out. Run inside the gym (CurrentOrganization).
 */
final class StaffRecipients
{
    /**
     * Money taken or owed at the branch: owners, managers and accountants who
     * work there.
     *
     * @return Collection<int, Staff>
     */
    public static function forMoneyAt(Branch $branch): Collection
    {
        return self::withRolesAt(self::ROLES_FOR_MONEY, [$branch->getKey()]);
    }

    /**
     * Members of the branch, by home branch: owners, managers and
     * receptionists who work there.
     *
     * @return Collection<int, Staff>
     */
    public static function forMembersAt(Branch $branch): Collection
    {
        return self::withRolesAt(self::ROLES_FOR_MEMBERS, [$branch->getKey()]);
    }

    /**
     * Members turned away at the branch's door (ADR 0050): owners and
     * managers who work there.
     *
     * @return Collection<int, Staff>
     */
    public static function forTheDoorAt(Branch $branch): Collection
    {
        return self::withRolesAt(self::ROLES_FOR_THE_DOOR, [$branch->getKey()]);
    }

    /**
     * The branch's class timetable (ADR 0056): owners and managers who work
     * there.
     *
     * @return Collection<int, Staff>
     */
    public static function forTheTimetableAt(Branch $branch): Collection
    {
        return self::withRolesAt(self::ROLES_FOR_THE_TIMETABLE, [$branch->getKey()]);
    }

    /**
     * Someone late for their shift at the branch (ADR 0079): owners and
     * managers who work there.
     *
     * @return Collection<int, Staff>
     */
    public static function forTheRotaAt(Branch $branch): Collection
    {
        return self::withRolesAt(self::ROLES_FOR_THE_ROTA, [$branch->getKey()]);
    }

    /**
     * What someone asks about their shifts (ADR 0085): the owners and
     * managers who manage them, never themselves.
     *
     * @return Collection<int, Staff>
     */
    public static function forRequestsOf(Staff $person): Collection
    {
        return self::withRolesAt(self::ROLES_FOR_THE_ROTA, null)
            ->filter(fn (Staff $staff): bool => ! $staff->is($person) && $person->role->isManagedBy($staff->role) && $staff->covers($person))
            ->values();
    }

    /**
     * A swap of shifts to approve (ADR 0085): the owners and managers who
     * manage both people.
     *
     * @return Collection<int, Staff>
     */
    public static function forSwap(ShiftSwap $swap): Collection
    {
        $colleague = $swap->colleague()->firstOrFail();

        return self::forRequestsOf($swap->staff()->firstOrFail())
            ->filter(fn (Staff $staff): bool => ! $staff->is($colleague) && $colleague->role->isManagedBy($staff->role) && $staff->covers($colleague))
            ->values();
    }

    /**
     * Staff pay waiting for approval (ADR 0080): the owners.
     *
     * @return Collection<int, Staff>
     */
    public static function forPayToApprove(): Collection
    {
        return self::withRolesAt([StaffRole::Owner], null);
    }

    /**
     * Everyone who hears about members, at whatever branches they work: the
     * morning list is counted for each of them.
     *
     * @return Collection<int, Staff>
     */
    public static function forMembersAnywhere(): Collection
    {
        return self::withRolesAt(self::ROLES_FOR_MEMBERS, null);
    }

    /**
     * Someone who signed up online (ADR 0075): owners, managers and
     * receptionists at the branch they want, or at any when they named none.
     *
     * @return Collection<int, Staff>
     */
    public static function forLeadsAt(?Branch $branch): Collection
    {
        return $branch === null ? self::forMembersAnywhere() : self::forMembersAt($branch);
    }

    /**
     * The topics a role hears about, for choosing push and SMS (ADR 0035):
     * money for the roles that hear about money, members for those that hear
     * about members, and everyone their own shifts and pay (ADR 0079, 0080).
     *
     * @return list<StaffNotificationTopic>
     */
    public static function topicsFor(StaffRole $role): array
    {
        $topics = [];

        if (in_array($role, self::ROLES_FOR_MONEY, true)) {
            $topics[] = StaffNotificationTopic::OnlinePayments;
            $topics[] = StaffNotificationTopic::Refunds;
        }

        if (in_array($role, self::ROLES_FOR_MEMBERS, true)) {
            $topics[] = StaffNotificationTopic::AppFreezes;
            $topics[] = StaffNotificationTopic::MembersToCall;
            $topics[] = StaffNotificationTopic::Leads;
        }

        if (in_array($role, self::ROLES_FOR_THE_DOOR, true)) {
            $topics[] = StaffNotificationTopic::TurnedAway;
        }

        if (in_array($role, self::ROLES_FOR_THE_TIMETABLE, true)) {
            $topics[] = StaffNotificationTopic::Classes;
        }

        $topics[] = StaffNotificationTopic::Shifts;
        $topics[] = StaffNotificationTopic::Pay;

        return $topics;
    }

    /** The roles that hear about money. */
    private const ROLES_FOR_MONEY = [StaffRole::Owner, StaffRole::Manager, StaffRole::Accountant];

    /** The roles that hear about members turned away at the door (ADR 0050). */
    private const ROLES_FOR_THE_DOOR = [StaffRole::Owner, StaffRole::Manager];

    /** The roles that hear about the class timetable (ADR 0056). */
    private const ROLES_FOR_THE_TIMETABLE = [StaffRole::Owner, StaffRole::Manager];

    /** The roles that hear who is late for a shift (ADR 0079). */
    private const ROLES_FOR_THE_ROTA = [StaffRole::Owner, StaffRole::Manager];

    /** The roles that hear about members. */
    private const ROLES_FOR_MEMBERS = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist];

    /**
     * @param  list<StaffRole>  $roles
     * @param  list<int>|null  $branchIds
     * @return Collection<int, Staff>
     */
    private static function withRolesAt(array $roles, ?array $branchIds): Collection
    {
        return Staff::query()
            ->whereIn('role', $roles)
            ->atAnyOfBranches($branchIds)
            ->orderBy('id')
            ->get();
    }
}
