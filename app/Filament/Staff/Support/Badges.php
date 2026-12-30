<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Announcements\Enums\AnnouncementStatus;
use App\Domains\Attendance\Enums\CheckInMethod;
use App\Domains\Attendance\Enums\CheckInResult;
use App\Domains\Billing\Enums\AgreedPartStatus;
use App\Domains\Billing\Enums\AgreementStatus;
use App\Domains\Billing\Enums\CashHandoverStatus;
use App\Domains\Billing\Enums\ChapaMode;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Enums\ClassPassStatus;
use App\Domains\Imports\Enums\MemberImportRowOutcome;
use App\Domains\Imports\Enums\MemberImportStatus;
use App\Domains\Memberships\Enums\LeadNoteKind;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Enums\LeadStatus;
use App\Domains\Memberships\Enums\MembershipStatus;
use App\Domains\Memberships\Enums\ScheduledOfferStatus;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Payroll\Enums\BankFileStatus;
use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Enums\PayAccountStatus;
use App\Domains\Shifts\Enums\RequestStatus;
use App\Domains\Shifts\Enums\SwapStatus;
use App\Domains\Training\Enums\TrainingPackStatus;
use App\Domains\Training\Enums\TrainingSessionStatus;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

/**
 * How the panel shows the domains' statuses, methods and roles: one label,
 * colour and icon each, used by every badge column, entry and filter, so a
 * status looks the same everywhere (ADR 0033). It lives in the panel because
 * the domains never depend on Filament.
 */
final class Badges
{
    public static function label(?BackedEnum $value): string
    {
        return $value === null ? '' : __(self::englishLabel($value));
    }

    /**
     * The label in English, the key of its translation in lang/am.json.
     */
    private static function englishLabel(BackedEnum $value): string
    {
        return match (true) {
            $value instanceof PaymentLinkStatus => match ($value) {
                PaymentLinkStatus::Pending => 'Waiting',
                PaymentLinkStatus::Paid => 'Paid',
                PaymentLinkStatus::Cancelled => 'Cancelled',
                PaymentLinkStatus::RefundNeeded => 'Refund needed',
                PaymentLinkStatus::Refunded => 'Refunded',
            },
            $value instanceof CheckInResult => $value === CheckInResult::Allowed ? 'Let in' : 'Turned away',
            $value instanceof PaymentMethod => $value->label(),
            $value instanceof CheckInMethod => $value->label(),
            $value instanceof LeadStatus => $value->label(),
            $value instanceof LeadSource => $value->label(),
            $value instanceof LeadNoteKind => $value->label(),
            $value instanceof AgreementStatus => $value->label(),
            $value instanceof AgreedPartStatus => $value->label(),
            $value instanceof MonthPayStatus => $value->label(),
            $value instanceof PayAccountStatus => $value->label(),
            $value instanceof BankFileStatus => $value->label(),
            $value instanceof SwapStatus => $value->label(),
            $value === RequestStatus::Withdrawn => 'Taken back',
            $value instanceof StaffRole => Str::headline($value->value),
            $value instanceof TrainingSessionStatus && $value === TrainingSessionStatus::NoShow => 'No-show',
            $value instanceof ClassBookingStatus && $value === ClassBookingStatus::NoShow => 'No-show',
            $value instanceof ClassBookingStatus && $value === ClassBookingStatus::Attended => 'Came',
            $value instanceof ClassBookingStatus && $value === ClassBookingStatus::Waiting => 'Waiting list',
            $value instanceof ScheduledOfferStatus && $value === ScheduledOfferStatus::NotGiven => 'Not given: too many',
            $value instanceof TrainingSessionStatus && $value === TrainingSessionStatus::Done => 'Completed',
            $value instanceof TrainingSessionStatus && $value === TrainingSessionStatus::Requested => 'Asked for',
            default => Str::ucfirst(str_replace('_', ' ', (string) $value->value)),
        };
    }

    /**
     * A Filament colour: success, warning, danger, info, primary or gray.
     */
    public static function color(?BackedEnum $value): string
    {
        return match (true) {
            $value instanceof LeadStatus => match ($value) {
                LeadStatus::New => 'info',
                LeadStatus::Contacted => 'warning',
                LeadStatus::Trial => 'primary',
                LeadStatus::Joined => 'success',
                LeadStatus::Lost => 'gray',
            },
            $value instanceof AgreementStatus => match ($value) {
                AgreementStatus::Late => 'danger',
                AgreementStatus::OnTime => 'info',
                AgreementStatus::Paid => 'success',
                AgreementStatus::Ended => 'gray',
            },
            $value instanceof AgreedPartStatus => match ($value) {
                AgreedPartStatus::Late => 'danger',
                AgreedPartStatus::DueToday => 'warning',
                AgreedPartStatus::Paid => 'success',
                AgreedPartStatus::Upcoming, AgreedPartStatus::Ended => 'gray',
            },
            $value instanceof BankFileStatus => match ($value) {
                BankFileStatus::Open => 'warning',
                BankFileStatus::Paid => 'success',
                BankFileStatus::Cancelled => 'gray',
            },
            $value instanceof PayAccountStatus => match ($value) {
                PayAccountStatus::Waiting => 'warning',
                PayAccountStatus::InUse => 'success',
                PayAccountStatus::Refused => 'danger',
            },
            $value instanceof MonthPayStatus => match ($value) {
                MonthPayStatus::Preparing => 'gray',
                MonthPayStatus::Waiting => 'warning',
                MonthPayStatus::Approved => 'info',
                MonthPayStatus::Paid => 'success',
            },
            $value instanceof SwapStatus => match ($value) {
                SwapStatus::Asked, SwapStatus::Accepted => 'warning',
                SwapStatus::Approved => 'success',
                SwapStatus::Declined, SwapStatus::Refused => 'danger',
                SwapStatus::Withdrawn, SwapStatus::Lapsed => 'gray',
            },
            $value instanceof RequestStatus => match ($value) {
                RequestStatus::Waiting => 'warning',
                RequestStatus::Approved => 'success',
                RequestStatus::Refused => 'danger',
                RequestStatus::Withdrawn => 'gray',
            },
            $value instanceof InvoiceStatus => match ($value) {
                InvoiceStatus::Open => 'warning',
                InvoiceStatus::PartPaid => 'info',
                InvoiceStatus::Paid => 'success',
                InvoiceStatus::Cancelled => 'gray',
            },
            $value instanceof ClassBookingStatus => match ($value) {
                ClassBookingStatus::Booked => 'info',
                ClassBookingStatus::Waiting => 'warning',
                ClassBookingStatus::Attended => 'success',
                ClassBookingStatus::NoShow => 'danger',
                ClassBookingStatus::Cancelled => 'gray',
            },
            $value instanceof TrainingSessionStatus => match ($value) {
                TrainingSessionStatus::Requested => 'warning',
                TrainingSessionStatus::Booked => 'info',
                TrainingSessionStatus::Done => 'success',
                TrainingSessionStatus::NoShow => 'danger',
                TrainingSessionStatus::Cancelled, TrainingSessionStatus::Declined => 'gray',
            },
            $value instanceof TrainingPackStatus => match ($value) {
                TrainingPackStatus::Active => 'success',
                TrainingPackStatus::Upcoming => 'warning',
                TrainingPackStatus::UsedUp => 'info',
                TrainingPackStatus::Expired => 'gray',
                TrainingPackStatus::Cancelled => 'danger',
            },
            $value instanceof ClassPassStatus => match ($value) {
                ClassPassStatus::Active => 'success',
                ClassPassStatus::UsedUp => 'info',
                ClassPassStatus::Expired => 'gray',
                ClassPassStatus::Cancelled => 'danger',
            },
            $value instanceof MembershipStatus => match ($value) {
                MembershipStatus::Active => 'success',
                MembershipStatus::Frozen => 'info',
                MembershipStatus::Upcoming => 'warning',
                MembershipStatus::Expired => 'gray',
                MembershipStatus::Cancelled => 'danger',
            },
            $value instanceof PaymentLinkStatus => match ($value) {
                PaymentLinkStatus::Pending => 'warning',
                PaymentLinkStatus::Paid => 'success',
                PaymentLinkStatus::Cancelled, PaymentLinkStatus::Refunded => 'gray',
                PaymentLinkStatus::RefundNeeded => 'danger',
            },
            $value instanceof CheckInResult => $value === CheckInResult::Allowed ? 'success' : 'danger',
            $value instanceof PaymentType => $value === PaymentType::Payment ? 'success' : 'danger',
            $value instanceof PaymentMethod => match ($value) {
                PaymentMethod::Cash => 'success',
                PaymentMethod::Telebirr, PaymentMethod::CbeBirr => 'info',
                PaymentMethod::BankTransfer => 'gray',
                PaymentMethod::Chapa => 'primary',
                PaymentMethod::BroughtIn, PaymentMethod::PlanChange => 'gray',
            },
            $value instanceof StaffRole => match ($value) {
                StaffRole::Owner => 'primary',
                StaffRole::Manager => 'info',
                StaffRole::Accountant => 'success',
                StaffRole::Receptionist => 'warning',
                StaffRole::Trainer => 'gray',
            },
            $value instanceof AnnouncementStatus => match ($value) {
                AnnouncementStatus::Scheduled => 'warning',
                AnnouncementStatus::Sent => 'success',
                AnnouncementStatus::Cancelled => 'gray',
            },
            $value instanceof ScheduledOfferStatus => match ($value) {
                ScheduledOfferStatus::Scheduled => 'warning',
                ScheduledOfferStatus::Given => 'success',
                ScheduledOfferStatus::Cancelled => 'gray',
                ScheduledOfferStatus::NotGiven => 'danger',
            },
            $value instanceof CashHandoverStatus => match ($value) {
                CashHandoverStatus::Waiting => 'warning',
                CashHandoverStatus::Confirmed, CashHandoverStatus::Banked => 'success',
                CashHandoverStatus::Cancelled => 'gray',
            },
            $value instanceof ChapaMode => $value === ChapaMode::Live ? 'success' : 'warning',
            $value instanceof CheckInMethod => $value === CheckInMethod::Qr ? 'info' : 'gray',
            $value instanceof MemberImportStatus => match ($value) {
                MemberImportStatus::Checked => 'warning',
                MemberImportStatus::Importing => 'info',
                MemberImportStatus::Imported => 'success',
                MemberImportStatus::Discarded => 'gray',
            },
            $value instanceof MemberImportRowOutcome => match ($value) {
                MemberImportRowOutcome::Ready => 'info',
                MemberImportRowOutcome::Added => 'success',
                MemberImportRowOutcome::Duplicate => 'gray',
                MemberImportRowOutcome::Error, MemberImportRowOutcome::Failed => 'danger',
            },
            default => 'gray',
        };
    }

    public static function icon(?BackedEnum $value): ?Heroicon
    {
        return match (true) {
            $value instanceof LeadStatus => match ($value) {
                LeadStatus::New => Heroicon::OutlinedSparkles,
                LeadStatus::Contacted => Heroicon::OutlinedChatBubbleLeftRight,
                LeadStatus::Trial => Heroicon::OutlinedBeaker,
                LeadStatus::Joined => Heroicon::OutlinedCheckCircle,
                LeadStatus::Lost => Heroicon::OutlinedXCircle,
            },
            $value instanceof AgreementStatus => match ($value) {
                AgreementStatus::Late => Heroicon::OutlinedExclamationTriangle,
                AgreementStatus::OnTime => Heroicon::OutlinedClock,
                AgreementStatus::Paid => Heroicon::OutlinedCheckCircle,
                AgreementStatus::Ended => Heroicon::OutlinedXCircle,
            },
            $value instanceof AgreedPartStatus => match ($value) {
                AgreedPartStatus::Late => Heroicon::OutlinedExclamationTriangle,
                AgreedPartStatus::DueToday, AgreedPartStatus::Upcoming => Heroicon::OutlinedClock,
                AgreedPartStatus::Paid => Heroicon::OutlinedCheckCircle,
                AgreedPartStatus::Ended => Heroicon::OutlinedXCircle,
            },
            $value instanceof BankFileStatus => match ($value) {
                BankFileStatus::Open => Heroicon::OutlinedClock,
                BankFileStatus::Paid => Heroicon::OutlinedCheckCircle,
                BankFileStatus::Cancelled => Heroicon::OutlinedXCircle,
            },
            $value instanceof PayAccountStatus => match ($value) {
                PayAccountStatus::Waiting => Heroicon::OutlinedClock,
                PayAccountStatus::InUse => Heroicon::OutlinedCheckCircle,
                PayAccountStatus::Refused => Heroicon::OutlinedXCircle,
            },
            $value instanceof MonthPayStatus => match ($value) {
                MonthPayStatus::Preparing => Heroicon::OutlinedPencilSquare,
                MonthPayStatus::Waiting => Heroicon::OutlinedClock,
                MonthPayStatus::Approved => Heroicon::OutlinedCheckBadge,
                MonthPayStatus::Paid => Heroicon::OutlinedCheckCircle,
            },
            $value instanceof InvoiceStatus => match ($value) {
                InvoiceStatus::Open => Heroicon::OutlinedClock,
                InvoiceStatus::PartPaid => Heroicon::OutlinedAdjustmentsHorizontal,
                InvoiceStatus::Paid => Heroicon::OutlinedCheckCircle,
                InvoiceStatus::Cancelled => Heroicon::OutlinedXCircle,
            },
            $value instanceof TrainingSessionStatus => match ($value) {
                TrainingSessionStatus::Requested => Heroicon::OutlinedQuestionMarkCircle,
                TrainingSessionStatus::Booked => Heroicon::OutlinedCalendarDays,
                TrainingSessionStatus::Done => Heroicon::OutlinedCheckCircle,
                TrainingSessionStatus::NoShow => Heroicon::OutlinedNoSymbol,
                TrainingSessionStatus::Cancelled, TrainingSessionStatus::Declined => Heroicon::OutlinedXCircle,
            },
            $value instanceof TrainingPackStatus => match ($value) {
                TrainingPackStatus::Active => Heroicon::OutlinedCheckCircle,
                TrainingPackStatus::Upcoming => Heroicon::OutlinedClock,
                TrainingPackStatus::UsedUp => Heroicon::OutlinedCheckBadge,
                TrainingPackStatus::Expired => Heroicon::OutlinedMinusCircle,
                TrainingPackStatus::Cancelled => Heroicon::OutlinedXCircle,
            },
            $value instanceof ClassPassStatus => match ($value) {
                ClassPassStatus::Active => Heroicon::OutlinedCheckCircle,
                ClassPassStatus::UsedUp => Heroicon::OutlinedCheckBadge,
                ClassPassStatus::Expired => Heroicon::OutlinedMinusCircle,
                ClassPassStatus::Cancelled => Heroicon::OutlinedXCircle,
            },
            $value instanceof MembershipStatus => match ($value) {
                MembershipStatus::Active => Heroicon::OutlinedCheckCircle,
                MembershipStatus::Frozen => Heroicon::OutlinedPauseCircle,
                MembershipStatus::Upcoming => Heroicon::OutlinedClock,
                MembershipStatus::Expired => Heroicon::OutlinedMinusCircle,
                MembershipStatus::Cancelled => Heroicon::OutlinedXCircle,
            },
            $value instanceof PaymentLinkStatus => match ($value) {
                PaymentLinkStatus::Pending => Heroicon::OutlinedClock,
                PaymentLinkStatus::Paid => Heroicon::OutlinedCheckCircle,
                PaymentLinkStatus::Cancelled => Heroicon::OutlinedXCircle,
                PaymentLinkStatus::RefundNeeded => Heroicon::OutlinedExclamationTriangle,
                PaymentLinkStatus::Refunded => Heroicon::OutlinedArrowUturnLeft,
            },
            $value instanceof CheckInResult => $value === CheckInResult::Allowed ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedNoSymbol,
            $value instanceof PaymentType => $value === PaymentType::Payment ? Heroicon::OutlinedArrowDownLeft : Heroicon::OutlinedArrowUpRight,
            $value instanceof AnnouncementStatus => match ($value) {
                AnnouncementStatus::Scheduled => Heroicon::OutlinedClock,
                AnnouncementStatus::Sent => Heroicon::OutlinedPaperAirplane,
                AnnouncementStatus::Cancelled => Heroicon::OutlinedXCircle,
            },
            $value instanceof ScheduledOfferStatus => match ($value) {
                ScheduledOfferStatus::Scheduled => Heroicon::OutlinedClock,
                ScheduledOfferStatus::Given => Heroicon::OutlinedGift,
                ScheduledOfferStatus::Cancelled => Heroicon::OutlinedXCircle,
                ScheduledOfferStatus::NotGiven => Heroicon::OutlinedExclamationTriangle,
            },
            $value instanceof CheckInMethod => $value === CheckInMethod::Qr ? Heroicon::OutlinedQrCode : Heroicon::OutlinedComputerDesktop,
            $value instanceof MemberImportStatus => match ($value) {
                MemberImportStatus::Checked => Heroicon::OutlinedEye,
                MemberImportStatus::Importing => Heroicon::OutlinedArrowPath,
                MemberImportStatus::Imported => Heroicon::OutlinedCheckCircle,
                MemberImportStatus::Discarded => Heroicon::OutlinedXCircle,
            },
            $value instanceof MemberImportRowOutcome => match ($value) {
                MemberImportRowOutcome::Ready => Heroicon::OutlinedClock,
                MemberImportRowOutcome::Added => Heroicon::OutlinedCheckCircle,
                MemberImportRowOutcome::Duplicate => Heroicon::OutlinedDocumentDuplicate,
                MemberImportRowOutcome::Error, MemberImportRowOutcome::Failed => Heroicon::OutlinedExclamationTriangle,
            },
            default => null,
        };
    }

    /**
     * Every case of the enum as filter or select options, value => label.
     *
     * @param  class-string<BackedEnum>  $enum
     * @return array<string, string>
     */
    public static function options(string $enum): array
    {
        return collect($enum::cases())
            ->mapWithKeys(fn (BackedEnum $case): array => [(string) $case->value => self::label($case)])
            ->all();
    }

    /**
     * The colour of a promo code's status, as PromoCodeResource words it.
     */
    public static function promoCodeColor(string $status): string
    {
        return match ($status) {
            'Active' => 'success',
            'Upcoming' => 'warning',
            'Used up' => 'danger',
            default => 'gray',
        };
    }
}
