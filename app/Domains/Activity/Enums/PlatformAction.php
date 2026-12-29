<?php

declare(strict_types=1);

namespace App\Domains\Activity\Enums;

/**
 * What a platform admin did, for the admin log (ADR 0083).
 */
enum PlatformAction: string
{
    case GymOpened = 'gym_opened';
    case GymEdited = 'gym_edited';
    case GymPaused = 'gym_paused';
    case GymResumed = 'gym_resumed';
    case GymClosed = 'gym_closed';
    case GymReopened = 'gym_reopened';
    case OwnerInvited = 'owner_invited';
    case SupportVisitStarted = 'support_visit_started';
    case BillingSetUp = 'billing_set_up';
    case BillingChanged = 'billing_changed';
    case TrialExtended = 'trial_extended';
    case PlanRequestAccepted = 'plan_request_accepted';
    case PlanRequestDeclined = 'plan_request_declined';
    case ExtraGiven = 'extra_given';
    case ExtraExtended = 'extra_extended';
    case ExtraEnded = 'extra_ended';
    case InvoicePaymentRecorded = 'invoice_payment_recorded';
    case InvoiceVoided = 'invoice_voided';
    case InvoiceGivenTime = 'invoice_given_time';
    case PlanAdded = 'plan_added';
    case PlanEdited = 'plan_edited';
    case PlanRetired = 'plan_retired';
    case PlanOfferedAgain = 'plan_offered_again';
    case PlatformDetailsChanged = 'platform_details_changed';
    case HolidayAdded = 'holiday_added';
    case HolidayCorrected = 'holiday_corrected';
    case HolidayRemoved = 'holiday_removed';
    case AdminAdded = 'admin_added';
    case AdminRoleChanged = 'admin_role_changed';
    case AdminRemoved = 'admin_removed';
    case AdminAuthenticatorReset = 'admin_authenticator_reset';
    case FailedJobsTriedAgain = 'failed_jobs_tried_again';
    case FailedJobsRemoved = 'failed_jobs_removed';

    public function label(): string
    {
        return match ($this) {
            self::GymOpened => 'Gym opened',
            self::GymEdited => 'Gym edited',
            self::GymPaused => 'Gym paused',
            self::GymResumed => 'Gym resumed',
            self::GymClosed => 'Gym closed',
            self::GymReopened => 'Gym reopened',
            self::OwnerInvited => 'Owner invited again',
            self::SupportVisitStarted => 'Support visit',
            self::BillingSetUp => 'Billing set up',
            self::BillingChanged => 'Plan or terms changed',
            self::TrialExtended => 'Trial extended',
            self::PlanRequestAccepted => 'Plan request accepted',
            self::PlanRequestDeclined => 'Plan request declined',
            self::ExtraGiven => 'Extra given',
            self::ExtraExtended => 'Extra extended',
            self::ExtraEnded => 'Extra ended',
            self::InvoicePaymentRecorded => 'Payment recorded',
            self::InvoiceVoided => 'Invoice voided',
            self::InvoiceGivenTime => 'More time to pay',
            self::PlanAdded => 'Plan added',
            self::PlanEdited => 'Plan edited',
            self::PlanRetired => 'Plan retired',
            self::PlanOfferedAgain => 'Plan offered again',
            self::PlatformDetailsChanged => 'Platform details changed',
            self::HolidayAdded => 'Holiday date added',
            self::HolidayCorrected => 'Holiday date corrected',
            self::HolidayRemoved => 'Holiday date removed',
            self::AdminAdded => 'Admin added',
            self::AdminRoleChanged => 'Kind of admin changed',
            self::AdminRemoved => 'Admin removed',
            self::AdminAuthenticatorReset => 'Authenticator reset',
            self::FailedJobsTriedAgain => 'Failed jobs tried again',
            self::FailedJobsRemoved => 'Failed jobs removed',
        };
    }

    /**
     * What it is about, to filter the log by.
     */
    public function kind(): PlatformActionKind
    {
        return match ($this) {
            self::GymOpened, self::GymEdited, self::GymPaused, self::GymResumed, self::GymClosed, self::GymReopened => PlatformActionKind::Gyms,
            self::OwnerInvited, self::SupportVisitStarted => PlatformActionKind::Support,
            self::BillingSetUp, self::BillingChanged, self::TrialExtended, self::PlanRequestAccepted, self::PlanRequestDeclined => PlatformActionKind::Billing,
            self::ExtraGiven, self::ExtraExtended, self::ExtraEnded => PlatformActionKind::Extras,
            self::InvoicePaymentRecorded, self::InvoiceVoided, self::InvoiceGivenTime => PlatformActionKind::Invoices,
            self::PlanAdded, self::PlanEdited, self::PlanRetired, self::PlanOfferedAgain => PlatformActionKind::Plans,
            self::AdminAdded, self::AdminRoleChanged, self::AdminRemoved, self::AdminAuthenticatorReset => PlatformActionKind::Admins,
            self::PlatformDetailsChanged, self::HolidayAdded, self::HolidayCorrected, self::HolidayRemoved => PlatformActionKind::Platform,
            self::FailedJobsTriedAgain, self::FailedJobsRemoved => PlatformActionKind::System,
        };
    }

    /**
     * What stops a gym, takes something back or changes who runs the
     * platform: shown in red.
     */
    public function isSerious(): bool
    {
        return in_array($this, [self::GymPaused, self::GymClosed, self::ExtraEnded, self::InvoiceVoided, self::PlatformDetailsChanged, self::AdminAdded, self::AdminRoleChanged, self::AdminRemoved, self::AdminAuthenticatorReset, self::FailedJobsRemoved], true);
    }
}
