<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Attendance\Enums\CheckInResult;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\InvoiceLine;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Members\Models\Member;
use App\Domains\Members\Photos\MemberPhoto;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\MembershipFreeze;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use App\Notifications\MessageText;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * A copy of everything the gym holds about one member, for them to keep
 * (ADR 0049): a ZIP with a short note in their language, their details,
 * memberships, payments, visits and inbox as CSV files, and their photo.
 * Written to a temporary file, which the download deletes once sent.
 */
final class MemberData
{
    public function __construct(
        private readonly Member $member,
        private readonly Organization $gym,
    ) {}

    /**
     * demo-gym-member-hana-girma-2026-11-28.zip
     */
    public function filename(): string
    {
        return "{$this->gym->slug}-member-".Str::slug($this->member->full_name, language: null)."-{$this->gym->today()->toDateString()}.zip";
    }

    /**
     * Write the ZIP and give its path.
     */
    public function write(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'member-data-');
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The member\'s data could not be written.');
        }

        $language = $this->member->messageLanguage()->value;
        $zip->addFromString('README.txt', __('This is everything :gym holds about you, as of :date. Each CSV file opens in Excel or Google Sheets.', ['gym' => $this->gym->name, 'date' => $this->gym->today()->toDateString()], $language)."\n");
        $zip->addFromString('details.csv', Csv::text(...$this->details()));
        $zip->addFromString('memberships.csv', Csv::text(...$this->memberships()));
        $zip->addFromString('payments.csv', Csv::text(...$this->payments()));
        $zip->addFromString('invoices.csv', Csv::text(...$this->invoices()));
        $zip->addFromString('agreed-parts.csv', Csv::text(...$this->agreedParts()));
        $zip->addFromString('visits.csv', Csv::text(...$this->visits()));
        $zip->addFromString('measurements.csv', Csv::text(...$this->measurements()));
        $zip->addFromString('goals.csv', Csv::text(...$this->goals()));
        $zip->addFromString('messages.csv', Csv::text(...$this->messages($language)));

        $photo = app(MemberPhoto::class)->contentsOf($this->member);

        if ($photo !== null) {
            $zip->addFromString('photo.jpg', $photo);
        }

        $zip->close();

        return $path;
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function details(): array
    {
        $member = $this->member;
        $pushes = array_keys(array_filter($member->pushPreferences()));

        return [
            ['Name', 'Phone', 'Email', 'Gender', 'Date of birth', 'Emergency contact', 'Emergency phone', 'Home branch', 'Message language', 'Pushes about', 'Member since', 'Invite code', 'Sent by another member on'],
            [[
                $member->full_name,
                (string) $member->phone,
                (string) $member->email,
                $member->gender === null ? '' : ucfirst($member->gender->value),
                $member->date_of_birth?->format('Y-m-d') ?? '',
                (string) $member->emergency_contact_name,
                (string) $member->emergency_contact_phone,
                (string) $member->homeBranch?->name,
                $member->messageLanguage()->value,
                implode(', ', $pushes),
                $this->moment($member->created_at),
                (string) $member->referral_code,
                $this->moment($member->referred_at),
            ]],
        ];
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function memberships(): array
    {
        $today = $this->gym->today();
        $rows = [];

        foreach (Membership::query()->where('member_id', $this->member->getKey())->with(['plan' => fn ($query) => $query->withTrashed(), 'freezes'])->orderBy('starts_on')->get() as $membership) {
            $rows[] = [
                (string) $membership->plan?->name,
                $membership->starts_on->format('Y-m-d'),
                $membership->ends_on->format('Y-m-d'),
                ucfirst($membership->statusOn($today)->value),
                $membership->price->toDecimal(),
                $membership->price->currency->value,
                (string) $membership->discount_reason,
                implode('; ', $membership->freezes->map(fn (MembershipFreeze $freeze): string => $freeze->starts_on->format('Y-m-d').' to '.$freeze->ends_on->format('Y-m-d'))->all()),
                $this->moment($membership->cancelled_at),
            ];
        }

        return [['Plan', 'Starts on', 'Ends on', 'Status', 'Price', 'Currency', 'Discount reason', 'Frozen', 'Cancelled at'], $rows];
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function payments(): array
    {
        $rows = [];
        $payments = Payment::query()
            ->where('member_id', $this->member->getKey())
            ->with(['membership.plan', 'trainingPack.package', 'classPass.passType', 'invoice', 'shopSale', 'branch'])
            ->orderBy('paid_on')
            ->orderBy('receipt_number')
            ->get();

        foreach ($payments as $payment) {
            $amount = $payment->type === PaymentType::Refund ? $payment->amount->negate() : $payment->amount;
            $rows[] = [
                (string) $payment->receipt_number,
                $payment->paid_on->format('Y-m-d'),
                $payment->type === PaymentType::Refund ? 'Refund' : 'Payment',
                $payment->paidForName(),
                $amount->toDecimal(),
                $amount->currency->value,
                $payment->method->label(),
                (string) $payment->branch?->name,
                $this->moment($payment->voided_at),
            ];
        }

        return [['Receipt', 'Paid on', 'Type', 'Plan', 'Amount', 'Currency', 'Method', 'Branch', 'Voided at'], $rows];
    }

    /**
     * The invoices raised to the member, one row each with its lines (ADR 0071).
     *
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function invoices(): array
    {
        $rows = [];

        foreach (Invoice::query()->where('member_id', $this->member->getKey())->with(['lines', 'branch'])->orderBy('number')->get() as $invoice) {
            $rows[] = [
                $invoice->label(),
                $invoice->issued_on->format('Y-m-d'),
                $invoice->due_on?->format('Y-m-d') ?? '',
                implode('; ', $invoice->lines->map(fn (InvoiceLine $line): string => "{$line->quantity} x {$line->description} at {$line->unit_price->toDecimal()}")->all()),
                $invoice->total->toDecimal(),
                $invoice->total->currency->value,
                (string) $invoice->note,
                $invoice->branch->name,
                $this->moment($invoice->cancelled_at),
            ];
        }

        return [['Invoice', 'Raised on', 'Due by', 'Lines', 'Total', 'Currency', 'Note', 'Branch', 'Cancelled at'], $rows];
    }

    /**
     * What the member agreed to pay in parts, one row a part (ADR 0077).
     *
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function agreedParts(): array
    {
        $rows = [];

        foreach (PaymentAgreement::query()->where('member_id', $this->member->getKey())->with(['parts', 'membership.plan', 'trainingPack', 'classPass'])->orderBy('id')->get() as $agreement) {
            foreach ($agreement->parts as $part) {
                $rows[] = [
                    $agreement->saleName(),
                    $agreement->agreed_on->format('Y-m-d'),
                    (string) $part->number,
                    $part->due_on->format('Y-m-d'),
                    $part->amount->toDecimal(),
                    $part->amount->currency->value,
                    (string) $agreement->note,
                    $this->moment($agreement->ended_at),
                ];
            }
        }

        return [['For', 'Agreed on', 'Part', 'Due by', 'Amount', 'Currency', 'Note', 'Ended at'], $rows];
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function visits(): array
    {
        $rows = [];

        foreach (CheckIn::query()->where('member_id', $this->member->getKey())->with('branch')->orderBy('checked_in_at')->lazy(500) as $checkIn) {
            $rows[] = [
                $this->moment($checkIn->checked_in_at),
                (string) $checkIn->branch?->name,
                $checkIn->result === CheckInResult::Allowed ? 'Let in' : 'Turned away',
                $checkIn->reason_code?->label() ?? '',
                $checkIn->method->label(),
            ];
        }

        return [['When', 'Branch', 'Result', 'Reason', 'How'], $rows];
    }

    /**
     * The member's body measurements, oldest first (ADR 0074).
     *
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function measurements(): array
    {
        $rows = [];

        foreach (Measurement::query()->where('member_id', $this->member->getKey())->with('recordedBy.user')->orderBy('taken_on')->orderBy('id')->get() as $measurement) {
            $rows[] = [
                $measurement->taken_on->format('Y-m-d'),
                ...array_map(fn (Measure $measure): string => (string) $measurement->valueOf($measure), Measure::cases()),
                (string) $measurement->note,
                $measurement->recorded_by_staff_id === null ? 'You' : (string) $measurement->recordedBy?->user?->name,
            ];
        }

        return [['Taken on', ...array_map(fn (Measure $measure): string => "{$measure->label()} ({$measure->unit()})", Measure::cases()), 'Note', 'Recorded by'], $rows];
    }

    /**
     * The member's goals, oldest first (ADR 0074).
     *
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function goals(): array
    {
        $rows = [];
        $today = $this->gym->today();

        foreach (ProgressGoal::query()->where('member_id', $this->member->getKey())->orderBy('id')->get() as $goal) {
            $rows[] = [
                $goal->measure->label(),
                $goal->measure->format($goal->start_value),
                $goal->measure->format($goal->target),
                $goal->by_on?->format('Y-m-d') ?? '',
                $goal->statusOn($today)->label(),
                $this->moment($goal->created_at === null ? null : CarbonImmutable::parse($goal->created_at)),
                $this->moment($goal->reached_at),
            ];
        }

        return [['Measure', 'From', 'Target', 'By', 'Status', 'Set at', 'Reached at'], $rows];
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function messages(string $language): array
    {
        $rows = [];

        foreach (DatabaseNotification::query()->where('notifiable_type', 'member')->where('notifiable_id', $this->member->getKey())->orderBy('created_at')->get() as $message) {
            $type = (string) $message->type;
            $details = (array) ($message->data['details'] ?? []);
            $rows[] = [
                $this->moment($message->created_at),
                MessageText::title($type, $details, $language),
                MessageText::body($type, $details, $language),
                $this->moment($message->read_at),
            ];
        }

        return [['Sent', 'Title', 'Message', 'Read at'], $rows];
    }

    /**
     * A moment where the gym is: 2026-11-13 07:30, or empty.
     */
    private function moment(?CarbonInterface $moment): string
    {
        return $moment === null ? '' : $moment->setTimezone($this->gym->timezone)->format('Y-m-d H:i');
    }
}
