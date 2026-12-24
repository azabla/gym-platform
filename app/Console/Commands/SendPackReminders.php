<?php

namespace App\Console\Commands;

use App\Domains\Billing\Models\AgreedPart;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Notifications\AgreedPartReminder;
use App\Notifications\ClassPassReminder;
use App\Notifications\InvoiceReminder;
use App\Notifications\MemberNotification;
use App\Notifications\TrainingPackReminder;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SendPackReminders extends Command
{
    /**
     * The days before a pack or pass ends when its member is reminded of what is left.
     */
    private const DAYS_BEFORE_END = [3, 1];

    /**
     * The hour, in each gym's time zone, from which the day's reminders go out.
     */
    private const SEND_FROM_HOUR = 9;

    /**
     * How recently the last session or class must have been used for "used
     * up" to be sent, so packs used up long ago aren't messaged.
     */
    private const USED_UP_WITHIN_DAYS = 2;

    /**
     * The days before an invoice or an agreed part is due when its member is
     * reminded of what is still owed: 3 days before, on the day and 3 days
     * after.
     */
    private const DAYS_BEFORE_DUE = [3, 0, -3];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'notifications:send-pack-reminders';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Tell members their training pack or class pass is running low, used up or ending soon, or an invoice or a part they agreed to pay is coming due or late';

    /**
     * Execute the console command. It runs every hour; each gym's reminders
     * go out from 09:00 where the gym is, and each is sent once, however
     * often the command runs (sent_pack_reminders). "Running low" and "used
     * up" aren't sent to a member who has another pack (or pass) with
     * something left to book, nor "running low" about a single session or
     * class, such as a drop-in. See ADR 0059. Invoices still owed on are
     * reminded of 3 days before they are due, on the day and 3 days after
     * (ADR 0072), and so are the parts members agreed to pay (ADR 0077).
     */
    public function handle(CurrentOrganization $currentOrganization): int
    {
        $sent = 0;

        foreach (Organization::query()->active()->orderBy('id')->get() as $organization) {
            if (CarbonImmutable::now($organization->timezone)->hour < self::SEND_FROM_HOUR) {
                continue;
            }

            $sent += (int) $currentOrganization->run($organization, fn (): int => $this->remindAboutTraining($organization) + $this->remindAboutClassPasses($organization) + $this->remindAboutInvoices($organization) + $this->remindAboutAgreedParts($organization));
        }

        $this->info("Sent {$sent} pack ".Str::plural('reminder', $sent).'.');

        return self::SUCCESS;
    }

    private function remindAboutTraining(Organization $organization): int
    {
        $today = $organization->today();
        $usedUpSince = CarbonImmutable::now()->subDays(self::USED_UP_WITHIN_DAYS);

        /** @var Collection<int, TrainingPack> $packs */
        $packs = TrainingPack::query()
            ->notCancelled()
            ->whereDate('ends_on', '>=', $today->subDays(self::USED_UP_WITHIN_DAYS)->toDateString())
            ->whereHas('member', fn (Builder $query) => $query->whereNull('deleted_at'))
            ->withSessionCounts()
            ->withMax(['sessions as last_used_at' => fn (Builder $sessions) => $sessions->whereIn('status', TrainingSessionStatus::using())], 'marked_at')
            ->with(['member', 'organization'])
            ->orderBy('id')
            ->get();

        $membersWithSessionsToBook = $this->membersWith($packs->filter(fn (TrainingPack $pack): bool => ! $pack->ends_on->lessThan($today) && $pack->sessionsLeftToBook() > 0));
        $sent = 0;

        foreach ($packs as $pack) {
            $hasAnother = ($membersWithSessionsToBook[$pack->member_id] ?? 0) > ($pack->sessionsLeftToBook() > 0 && ! $pack->ends_on->lessThan($today) ? 1 : 0);

            if ($pack->sessionsLeft() === 0) {
                if (! $hasAnother && $this->usedSince($pack->getAttribute('last_used_at'), $usedUpSince)) {
                    $sent += $this->sendOnce($pack, 'training_used_up', 0, fn (): MemberNotification => TrainingPackReminder::usedUp($pack));
                }

                continue;
            }

            if ($pack->ends_on->lessThan($today)) {
                continue;
            }

            if (! $hasAnother && $pack->sessions_count > 1 && $pack->sessionsLeftToBook() <= 1) {
                $sent += $this->sendOnce($pack, 'training_running_low', 0, fn (): MemberNotification => TrainingPackReminder::runningLow($pack));
            }

            $daysLeft = (int) $today->diffInDays($pack->ends_on);

            if (in_array($daysLeft, self::DAYS_BEFORE_END, true) && $pack->sessionsLeftToBook() > 0) {
                $sent += $this->sendOnce($pack, 'training_ending', $daysLeft, fn (): MemberNotification => TrainingPackReminder::ending($pack, $daysLeft));
            }
        }

        return $sent;
    }

    private function remindAboutClassPasses(Organization $organization): int
    {
        $today = $organization->today();
        $usedUpSince = CarbonImmutable::now()->subDays(self::USED_UP_WITHIN_DAYS);

        /** @var Collection<int, ClassPass> $passes */
        $passes = ClassPass::query()
            ->notCancelled()
            ->whereDate('ends_on', '>=', $today->subDays(self::USED_UP_WITHIN_DAYS)->toDateString())
            ->whereHas('member', fn (Builder $query) => $query->whereNull('deleted_at'))
            ->withClassCounts()
            ->withMax(['bookings as last_used_at' => fn (Builder $bookings) => $bookings->whereIn('status', [ClassBookingStatus::Attended, ClassBookingStatus::NoShow])], 'marked_at')
            ->with(['member', 'organization'])
            ->orderBy('id')
            ->get();

        $membersWithClassesToBook = $this->membersWith($passes->filter(fn (ClassPass $pass): bool => ! $pass->ends_on->lessThan($today) && $pass->classesLeftToBook() > 0));
        $sent = 0;

        foreach ($passes as $pass) {
            $hasAnother = ($membersWithClassesToBook[$pass->member_id] ?? 0) > ($pass->classesLeftToBook() > 0 && ! $pass->ends_on->lessThan($today) ? 1 : 0);

            if ($pass->classesLeft() === 0) {
                if (! $hasAnother && $this->usedSince($pass->getAttribute('last_used_at'), $usedUpSince)) {
                    $sent += $this->sendOnce($pass, 'class_pass_used_up', 0, fn (): MemberNotification => ClassPassReminder::usedUp($pass));
                }

                continue;
            }

            if ($pass->ends_on->lessThan($today)) {
                continue;
            }

            if (! $hasAnother && $pass->classes_count > 1 && $pass->classesLeftToBook() <= 1) {
                $sent += $this->sendOnce($pass, 'class_pass_running_low', 0, fn (): MemberNotification => ClassPassReminder::runningLow($pass));
            }

            $daysLeft = (int) $today->diffInDays($pass->ends_on);

            if (in_array($daysLeft, self::DAYS_BEFORE_END, true) && $pass->classesLeftToBook() > 0) {
                $sent += $this->sendOnce($pass, 'class_pass_ending', $daysLeft, fn (): MemberNotification => ClassPassReminder::ending($pass, $daysLeft));
            }
        }

        return $sent;
    }

    private function remindAboutInvoices(Organization $organization): int
    {
        $today = $organization->today();

        /** @var array<int, Invoice> $invoices */
        $invoices = Invoice::query()
            ->notCancelled()
            ->whereIn('due_on', array_map(fn (int $days): string => $today->addDays($days)->toDateString(), self::DAYS_BEFORE_DUE))
            ->whereHas('member', fn (Builder $query) => $query->whereNull('deleted_at'))
            ->with(['member', 'organization'])
            ->orderBy('id')
            ->get()
            ->keyBy('id')
            ->all();

        $balances = Payment::balancesOfInvoices($invoices);
        $sent = 0;

        foreach ($invoices as $invoice) {
            $owed = $balances[$invoice->id]->balanceDue;

            if ($invoice->due_on === null || ! $owed->isPositive()) {
                continue;
            }

            $daysBeforeDue = (int) $today->diffInDays($invoice->due_on, false);
            $sent += match ($daysBeforeDue) {
                0 => $this->sendOnce($invoice, 'invoice_due_today', 0, fn (): MemberNotification => InvoiceReminder::dueToday($invoice, $owed)),
                default => $daysBeforeDue > 0
                    ? $this->sendOnce($invoice, 'invoice_due_soon', $daysBeforeDue, fn (): MemberNotification => InvoiceReminder::dueSoon($invoice, $owed))
                    : $this->sendOnce($invoice, 'invoice_overdue', $daysBeforeDue, fn (): MemberNotification => InvoiceReminder::overdue($invoice, $owed)),
            };
        }

        return $sent;
    }

    /**
     * The parts due on one of the days with something still owed on them,
     * but for agreements made today, which the member was just told about.
     */
    private function remindAboutAgreedParts(Organization $organization): int
    {
        $today = $organization->today();
        $days = array_map(fn (int $days): string => $today->addDays($days)->toDateString(), self::DAYS_BEFORE_DUE);

        /** @var array<int, PaymentAgreement> $agreements */
        $agreements = PaymentAgreement::query()
            ->running()
            ->whereDate('agreed_on', '<', $today->toDateString())
            ->whereHas('parts', fn (Builder $query) => $query->whereIn('due_on', $days))
            ->whereHas('member', fn (Builder $query) => $query->whereNull('deleted_at'))
            ->with(['member', 'organization'])
            ->orderBy('id')
            ->get()
            ->keyBy('id')
            ->all();

        $sent = 0;

        foreach (PaymentAgreement::standingsOf($agreements, $today) as $agreementId => $standing) {
            $agreement = $agreements[$agreementId];

            foreach ($standing->parts as $part) {
                if (! $part->owed->isPositive() || ! in_array($part->part->due_on->toDateString(), $days, true)) {
                    continue;
                }

                $daysBeforeDue = (int) $today->diffInDays($part->part->due_on, false);
                $sent += match (true) {
                    $daysBeforeDue > 0 => $this->sendOnce($part->part, 'part_due_soon', $daysBeforeDue, fn (): MemberNotification => AgreedPartReminder::dueSoon($agreement, $part), $agreement->member),
                    $daysBeforeDue === 0 => $this->sendOnce($part->part, 'part_due_today', 0, fn (): MemberNotification => AgreedPartReminder::dueToday($agreement, $part), $agreement->member),
                    default => $this->sendOnce($part->part, 'part_late', $daysBeforeDue, fn (): MemberNotification => AgreedPartReminder::late($agreement, $part), $agreement->member),
                };
            }
        }

        return $sent;
    }

    /**
     * How many of the packs or passes each member has.
     *
     * @param  Collection<int, TrainingPack>|Collection<int, ClassPass>  $packs
     * @return array<int, int>
     */
    private function membersWith(Collection $packs): array
    {
        $counts = [];

        foreach ($packs as $pack) {
            $counts[$pack->member_id] = ($counts[$pack->member_id] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Whether the last session or class was used (marked) since the moment.
     */
    private function usedSince(mixed $lastUsedAt, CarbonImmutable $since): bool
    {
        return is_string($lastUsedAt) && ! CarbonImmutable::parse($lastUsedAt)->lessThan($since);
    }

    /**
     * Send the reminder unless it was sent before. Returns 1 if it was sent
     * now. An agreed part doesn't name its member, so they are given.
     *
     * @param  Closure(): MemberNotification  $reminder
     */
    private function sendOnce(TrainingPack|ClassPass|Invoice|AgreedPart $pack, string $type, int $daysBeforeEnd, Closure $reminder, ?Member $member = null): int
    {
        $isNew = DB::table('sent_pack_reminders')->insertOrIgnore([
            'organization_id' => $pack->organization_id,
            'training_pack_id' => $pack instanceof TrainingPack ? $pack->id : null,
            'class_pass_id' => $pack instanceof ClassPass ? $pack->id : null,
            'invoice_id' => $pack instanceof Invoice ? $pack->id : null,
            'agreed_part_id' => $pack instanceof AgreedPart ? $pack->id : null,
            'type' => $type,
            'days_before_end' => $daysBeforeEnd,
            'sent_at' => CarbonImmutable::now(),
        ]) === 1;

        $member ??= $pack instanceof AgreedPart ? null : $pack->member;

        if ($isNew && $member instanceof Member) {
            $member->notify($reminder());
        }

        return $isNew ? 1 : 0;
    }
}
