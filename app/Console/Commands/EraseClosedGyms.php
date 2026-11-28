<?php

namespace App\Console\Commands;

use App\Domains\Billing\Receipts\ExpenseReceipt;
use App\Domains\Identity\Models\User;
use App\Domains\Members\Photos\MemberPhoto;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Notifications\GymClosed;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EraseClosedGyms extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'gyms:erase-closed';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remind the owners of closed gyms a week before their data is erased, and erase it on the day';

    /** How many days before erasing the owners are reminded. */
    public const REMIND_DAYS_BEFORE = 7;

    /**
     * Runs daily over the gyms closed for good and not yet erased (ADR 0048),
     * in each gym's own today: a week before the erase date the owners are
     * reminded once, and on the date the gym's people are forgotten. What
     * the money was stays, as amounts, dates and plans with no one named.
     */
    public function handle(CurrentOrganization $currentOrganization, MemberPhoto $photos, ExpenseReceipt $receipts): int
    {
        $reminded = 0;
        $erased = 0;

        foreach (Organization::query()->whereNotNull('closed_at')->whereNull('erased_at')->orderBy('id')->get() as $gym) {
            $today = $gym->today();

            if ($gym->erase_on !== null && ! $today->lessThan($gym->erase_on)) {
                $currentOrganization->run($gym, fn (): bool => $this->erase($gym, $photos, $receipts));
                $erased++;
            } elseif ($gym->erase_on !== null && $gym->erase_reminder_sent_at === null && ! $today->lessThan($gym->erase_on->subDays(self::REMIND_DAYS_BEFORE))) {
                GymClosed::for($gym, reminder: true)->toOwnersOf($gym);
                $gym->markEraseReminderSent();
                $reminded++;
            }
        }

        $this->info("Reminded the owners of {$reminded} ".Str::plural('gym', $reminded).", erased {$erased} ".Str::plural('gym', $erased).'.');

        return self::SUCCESS;
    }

    /**
     * Forget the gym's people: members, staff who belong nowhere else, what
     * staff wrote about them, the money log, photos and receipts.
     */
    private function erase(Organization $gym, MemberPhoto $photos, ExpenseReceipt $receipts): bool
    {
        $gymId = (int) $gym->getKey();
        $memberIds = DB::table('members')->where('organization_id', $gymId)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $memberPhones = DB::table('members')->where('organization_id', $gymId)->pluck('phone')->map(fn (mixed $phone): string => (string) $phone)->all();
        $staffIds = DB::table('staff')->where('organization_id', $gymId)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $staffUserIds = DB::table('staff')->where('organization_id', $gymId)->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();
        $usersToErase = $this->usersBelongingNowhereElse($gymId, $staffUserIds, $memberPhones);

        $photos->removeAllOf($gym);

        DB::transaction(function () use ($gym, $gymId, $memberIds, $staffIds, $usersToErase): void {
            $now = CarbonImmutable::now();
            $gym->markErased();

            // The money log names people, so it goes; the trigger allows it only now the gym is marked erased.
            DB::table('activity_records')->where('organization_id', $gymId)->delete();

            DB::table('members')->where('organization_id', $gymId)->update([
                'full_name' => 'Erased member',
                'phone' => DB::raw("'erased:' || id"),
                'email' => null,
                'gender' => null,
                'date_of_birth' => null,
                'emergency_contact_name' => null,
                'emergency_contact_phone' => null,
                'photo_path' => null,
                'notification_preferences' => null,
                'deleted_at' => DB::raw('COALESCE(deleted_at, NOW())'),
            ]);
            DB::table('member_import_rows')->where('organization_id', $gymId)->delete();
            DB::table('access_credentials')->where('organization_id', $gymId)->whereNull('revoked_at')->update(['revoked_at' => $now, 'revoked_reason' => 'signed_out']);
            DB::table('notifications')->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('notifiable_type', 'member')->whereIn('notifiable_id', $memberIds))
                ->orWhere(fn ($query) => $query->where('notifiable_type', 'staff')->whereIn('notifiable_id', $staffIds)))
                ->delete();

            // What staff wrote, which may name people; the amounts and dates stay.
            DB::table('expenses')->where('organization_id', $gymId)->update(['payee' => null, 'reference' => null, 'note' => null, 'receipt_path' => null]);
            DB::table('repeating_expenses')->where('organization_id', $gymId)->update(['payee' => null, 'note' => null]);
            DB::table('cash_counts')->where('organization_id', $gymId)->update(['note' => null, 'check_note' => null]);

            DB::table('staff')->where('organization_id', $gymId)->whereNull('deleted_at')->update(['deleted_at' => $now]);

            foreach (User::query()->whereKey($usersToErase)->get() as $user) {
                $user->erase();
            }
        });

        $receipts->removeAllOf($gym);

        return true;
    }

    /**
     * The gym's staff and members' users who aren't staff or members at any
     * other gym, nor platform admins: theirs is the gym's data alone.
     *
     * @param  list<int>  $staffUserIds
     * @param  list<string>  $memberPhones
     * @return list<int>
     */
    private function usersBelongingNowhereElse(int $gymId, array $staffUserIds, array $memberPhones): array
    {
        return User::query()
            ->where(fn ($query) => $query->whereKey($staffUserIds)->orWhereIn('phone', $memberPhones))
            ->where('is_platform_admin', false)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('staff')
                ->whereColumn('staff.user_id', 'users.id')
                ->where('staff.organization_id', '<>', $gymId)
                ->whereNull('staff.deleted_at'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('members')
                ->whereColumn('members.phone', 'users.phone')
                ->where('members.organization_id', '<>', $gymId)
                ->whereNull('members.deleted_at'))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
}
