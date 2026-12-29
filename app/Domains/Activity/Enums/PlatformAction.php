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
    case InvoicePaymentRecorded = 'invoice_payment_recorded';
    case InvoiceVoided = 'invoice_voided';
    case InvoiceGivenTime = 'invoice_given_time';
    case PlanAdded = 'plan_added';
    case PlanEdited = 'plan_edited';
    case PlanRetired = 'plan_retired';
    case PlanOfferedAgain = 'plan_offered_again';
    case HolidayAdded = 'holiday_added';
    case HolidayCorrected = 'holiday_corrected';
    case HolidayRemoved = 'holiday_removed';
    case AdminAdded = 'admin_added';
    case AdminRoleChanged = 'admin_role_changed';
    case AdminRemoved = 'admin_removed';
    case AdminAuthenticatorReset = 'admin_authenticator_reset';
}
