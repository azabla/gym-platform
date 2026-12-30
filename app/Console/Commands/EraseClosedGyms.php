<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ErasesPeople;
use App\Domains\Billing\Receipts\ExpenseReceipt;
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
    use ErasesPeople;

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
        $usersToErase = $this->usersBelongingNowhereElse($gymId, $staffUserIds, $memberPhones, wholeGym: true);

        $photos->removeAllOf($gym);

        DB::transaction(function () use ($gym, $gymId, $memberIds, $staffIds, $usersToErase): void {
            $now = CarbonImmutable::now();
            $gym->markErased();

            // The money log names people, so it goes; the trigger allows it only now the gym is marked erased.
            DB::table('activity_records')->where('organization_id', $gymId)->delete();

            $this->eraseMembers($memberIds);
            DB::table('member_import_rows')->where('organization_id', $gymId)->delete();
            DB::table('leads')->where('organization_id', $gymId)->delete();
            DB::table('notifications')->where('notifiable_type', 'staff')->whereIn('notifiable_id', $staffIds)->delete();

            // What staff wrote, which may name people; the amounts and dates stay.
            DB::table('expenses')->where('organization_id', $gymId)->update(['payee' => null, 'reference' => null, 'note' => null, 'receipt_path' => null]);
            DB::table('repeating_expenses')->where('organization_id', $gymId)->update(['payee' => null, 'note' => null]);
            DB::table('cash_counts')->where('organization_id', $gymId)->update(['note' => null, 'check_note' => null]);
            // What owners wrote when they asked the platform for a plan, and why it was declined (ADR 0081).
            DB::table('plan_requests')->where('organization_id', $gymId)->update(['note' => null]);
            DB::table('plan_requests')->where('organization_id', $gymId)->whereNotNull('decline_reason')->update(['decline_reason' => '']);
            // Why staff were off, or their times corrected, may be about their health (ADR 0079).
            DB::table('shifts')->where('organization_id', $gymId)->update(['note' => null]);
            DB::table('staff_time_off')->where('organization_id', $gymId)->update(['reason' => null, 'kind' => null]);
            DB::table('trainer_time_off')->where('organization_id', $gymId)->update(['reason' => null, 'kind' => null]);
            DB::table('leave_requests')->where('organization_id', $gymId)->update(['reason' => null, 'kind' => null, 'answer_note' => null]);
            DB::table('shift_swaps')->where('organization_id', $gymId)->update(['note' => null, 'answer_note' => null]);
            DB::table('leave_days')->where('organization_id', $gymId)->delete();
            DB::table('clock_in_changes')->where('organization_id', $gymId)->update(['reason' => '']);
            // Why staff got more or less pay or an advance, and what it was sent with (ADR 0080).
            DB::table('month_pay_lines')->where('organization_id', $gymId)->whereNotNull('note')->update(['note' => '']);
            DB::table('pay_accounts')->where('organization_id', $gymId)->delete();
            DB::table('bank_file_lines')->where('organization_id', $gymId)->update(['holder_name' => '', 'number' => null, 'last_four' => '']);
            DB::table('repeating_amounts')->where('organization_id', $gymId)->update(['name' => '']);
            DB::table('month_pays')->where('organization_id', $gymId)->update(['paid_reference' => null]);
            DB::table('salary_advances')->where('organization_id', $gymId)->update(['reference' => null, 'note' => null]);
            DB::table('salary_advances')->where('organization_id', $gymId)->whereNotNull('cancel_reason')->update(['cancel_reason' => '']);

            DB::table('staff')->where('organization_id', $gymId)->whereNull('deleted_at')->update(['deleted_at' => $now]);

            $this->eraseUsers($usersToErase);
        });

        $receipts->removeAllOf($gym);

        return true;
    }
}
