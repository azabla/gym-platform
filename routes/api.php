<?php

use App\Http\Controllers\Api\V1\Auth\SmsCodeController;
use App\Http\Controllers\Api\V1\Auth\SmsTokenController;
use App\Http\Controllers\Api\V1\Auth\TokenController;
use App\Http\Controllers\Api\V1\ChapaCallbackController;
use App\Http\Controllers\Api\V1\Me\MyAccessCredentialController;
use App\Http\Controllers\Api\V1\Me\MyAnnouncementController;
use App\Http\Controllers\Api\V1\Me\MyBranchController;
use App\Http\Controllers\Api\V1\Me\MyCheckInController;
use App\Http\Controllers\Api\V1\Me\MyClassesController;
use App\Http\Controllers\Api\V1\Me\MyClassPassesController;
use App\Http\Controllers\Api\V1\Me\MyDashboardController;
use App\Http\Controllers\Api\V1\Me\MyDataController;
use App\Http\Controllers\Api\V1\Me\MyDeviceController;
use App\Http\Controllers\Api\V1\Me\MyFreezeController;
use App\Http\Controllers\Api\V1\Me\MyGymController;
use App\Http\Controllers\Api\V1\Me\MyInvoicesController;
use App\Http\Controllers\Api\V1\Me\MyLanguageController;
use App\Http\Controllers\Api\V1\Me\MyMembershipController;
use App\Http\Controllers\Api\V1\Me\MyNotificationController;
use App\Http\Controllers\Api\V1\Me\MyNotificationPreferenceController;
use App\Http\Controllers\Api\V1\Me\MyPaymentController;
use App\Http\Controllers\Api\V1\Me\MyPaymentLinkController;
use App\Http\Controllers\Api\V1\Me\MyPhotoController;
use App\Http\Controllers\Api\V1\Me\MyPlanController;
use App\Http\Controllers\Api\V1\Me\MyPlanPurchaseController;
use App\Http\Controllers\Api\V1\Me\MyProgressController;
use App\Http\Controllers\Api\V1\Me\MyPromoCodesController;
use App\Http\Controllers\Api\V1\Me\MyPushTokenController;
use App\Http\Controllers\Api\V1\Me\MyReferralsController;
use App\Http\Controllers\Api\V1\Me\MyTrainingController;
use App\Http\Controllers\Api\V1\Me\MyTrainingPurchaseController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\Organizations\AnnouncementController;
use App\Http\Controllers\Api\V1\Organizations\AudienceController;
use App\Http\Controllers\Api\V1\Organizations\BranchClosureController;
use App\Http\Controllers\Api\V1\Organizations\BranchController;
use App\Http\Controllers\Api\V1\Organizations\BranchOpeningHoursController;
use App\Http\Controllers\Api\V1\Organizations\BranchRulesController;
use App\Http\Controllers\Api\V1\Organizations\CashCountController;
use App\Http\Controllers\Api\V1\Organizations\CashHandoverController;
use App\Http\Controllers\Api\V1\Organizations\ChapaAccountController;
use App\Http\Controllers\Api\V1\Organizations\ChargeController;
use App\Http\Controllers\Api\V1\Organizations\CheckInController;
use App\Http\Controllers\Api\V1\Organizations\ClassesController;
use App\Http\Controllers\Api\V1\Organizations\ClassPassController;
use App\Http\Controllers\Api\V1\Organizations\ClockInController;
use App\Http\Controllers\Api\V1\Organizations\DashboardController;
use App\Http\Controllers\Api\V1\Organizations\DiscountGroupController;
use App\Http\Controllers\Api\V1\Organizations\DoorListController;
use App\Http\Controllers\Api\V1\Organizations\ExpenseCategoryController;
use App\Http\Controllers\Api\V1\Organizations\ExpenseController;
use App\Http\Controllers\Api\V1\Organizations\HolidayController;
use App\Http\Controllers\Api\V1\Organizations\InsightController;
use App\Http\Controllers\Api\V1\Organizations\InvoiceController;
use App\Http\Controllers\Api\V1\Organizations\LeadController;
use App\Http\Controllers\Api\V1\Organizations\LeaveController;
use App\Http\Controllers\Api\V1\Organizations\LeaveRequestController;
use App\Http\Controllers\Api\V1\Organizations\MemberController;
use App\Http\Controllers\Api\V1\Organizations\MemberDataController;
use App\Http\Controllers\Api\V1\Organizations\MemberDiscountGroupController;
use App\Http\Controllers\Api\V1\Organizations\MemberPhotoController;
use App\Http\Controllers\Api\V1\Organizations\MemberProgressController;
use App\Http\Controllers\Api\V1\Organizations\MemberPromoCodeController;
use App\Http\Controllers\Api\V1\Organizations\MembershipCancellationController;
use App\Http\Controllers\Api\V1\Organizations\MembershipController;
use App\Http\Controllers\Api\V1\Organizations\MembershipFreezeController;
use App\Http\Controllers\Api\V1\Organizations\MoneyLogController;
use App\Http\Controllers\Api\V1\Organizations\OfflineCheckInController;
use App\Http\Controllers\Api\V1\Organizations\OrganizationSettingsController;
use App\Http\Controllers\Api\V1\Organizations\PayAccountController;
use App\Http\Controllers\Api\V1\Organizations\PaymentAgreementController;
use App\Http\Controllers\Api\V1\Organizations\PaymentController;
use App\Http\Controllers\Api\V1\Organizations\PaymentLinkController;
use App\Http\Controllers\Api\V1\Organizations\PlanChangeController;
use App\Http\Controllers\Api\V1\Organizations\PlanController;
use App\Http\Controllers\Api\V1\Organizations\ProductController;
use App\Http\Controllers\Api\V1\Organizations\PromoCodeController;
use App\Http\Controllers\Api\V1\Organizations\PromoCodeOfferController;
use App\Http\Controllers\Api\V1\Organizations\RefundController;
use App\Http\Controllers\Api\V1\Organizations\RepeatingAnnouncementController;
use App\Http\Controllers\Api\V1\Organizations\RepeatingExpenseController;
use App\Http\Controllers\Api\V1\Organizations\RepeatingInvoiceController;
use App\Http\Controllers\Api\V1\Organizations\RepeatingOfferController;
use App\Http\Controllers\Api\V1\Organizations\ReportController;
use App\Http\Controllers\Api\V1\Organizations\RotaController;
use App\Http\Controllers\Api\V1\Organizations\ScheduledOfferController;
use App\Http\Controllers\Api\V1\Organizations\ShiftSwapController;
use App\Http\Controllers\Api\V1\Organizations\ShopSaleController;
use App\Http\Controllers\Api\V1\Organizations\StaffController;
use App\Http\Controllers\Api\V1\Organizations\StaffHoursController;
use App\Http\Controllers\Api\V1\Organizations\StaffNotificationController;
use App\Http\Controllers\Api\V1\Organizations\StaffNotificationPreferenceController;
use App\Http\Controllers\Api\V1\Organizations\StaffPayController;
use App\Http\Controllers\Api\V1\Organizations\StockController;
use App\Http\Controllers\Api\V1\Organizations\TrainerHoursController;
use App\Http\Controllers\Api\V1\Organizations\TrainerPayController;
use App\Http\Controllers\Api\V1\Organizations\TrainingController;
use App\Http\Controllers\Api\V1\Organizations\TrainingSessionController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::post('auth/tokens', [TokenController::class, 'store'])
        ->middleware('throttle:login')
        ->name('auth.tokens.store');

    // Members sign in to their app with a code sent to their phone (ADR 0010).
    Route::post('auth/sms-codes', [SmsCodeController::class, 'store'])
        ->middleware('throttle:sms-codes')
        ->name('auth.sms-codes.store');
    Route::post('auth/sms-tokens', [SmsTokenController::class, 'store'])
        ->middleware('throttle:sms-sign-in')
        ->name('auth.sms-tokens.store');

    // Chapa calls this after a member pays; it only makes us ask Chapa (ADR 0009).
    Route::match(['get', 'post'], 'chapa/callback', ChapaCallbackController::class)
        ->middleware('throttle:60,1')
        ->name('chapa.callback');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::delete('auth/tokens/current', [TokenController::class, 'destroy'])->name('auth.tokens.destroy');
        Route::get('me', MeController::class)->name('me');

        // This phone's push token from Firebase, for push notifications (ADR 0012).
        Route::put('me/push-token', [MyPushTokenController::class, 'update'])
            ->middleware('throttle:30,1')
            ->name('me.push-token.update');
        Route::delete('me/push-token', [MyPushTokenController::class, 'destroy'])->name('me.push-token.destroy');

        // The language my messages are written in, at every gym and as staff (ADR 0034).
        Route::put('me/language', [MyLanguageController::class, 'update'])
            ->middleware('throttle:30,1')
            ->name('me.language.update');

        // My photo, at every gym where my phone is registered (ADR 0036).
        Route::put('me/photo', [MyPhotoController::class, 'update'])
            ->middleware('throttle:10,1')
            ->name('me.photo.update');
        Route::delete('me/photo', [MyPhotoController::class, 'destroy'])->name('me.photo.destroy');

        // The members app: the gyms where my phone number is registered, and my records at each (ADR 0010).
        // The phones signed in as the user, to sign out a lost one (ADR 0046).
        Route::get('me/devices', [MyDeviceController::class, 'index'])->name('me.devices.index');
        Route::delete('me/devices/{device}', [MyDeviceController::class, 'destroy'])->whereNumber('device')->name('me.devices.destroy');

        Route::get('me/gyms', [MyGymController::class, 'index'])->name('me.gyms.index');

        Route::prefix('me/gyms/{organization}')
            ->middleware('member')
            ->name('me.gyms.')
            ->group(function (): void {
                Route::get('dashboard', MyDashboardController::class)->name('dashboard');
                Route::get('branches', [MyBranchController::class, 'index'])->name('branches.index');
                Route::get('memberships', [MyMembershipController::class, 'index'])->name('memberships.index');
                Route::get('plans', [MyPlanController::class, 'index'])->name('plans.index');
                Route::post('plans/{plan}/purchase', [MyPlanPurchaseController::class, 'store'])
                    ->whereNumber('plan')
                    ->middleware('throttle:10,1')
                    ->name('plans.purchase.store');
                Route::get('memberships/{membership}', [MyMembershipController::class, 'show'])
                    ->whereNumber('membership')
                    ->name('memberships.show');
                Route::get('payments', [MyPaymentController::class, 'index'])->name('payments.index');
                Route::get('check-ins', [MyCheckInController::class, 'index'])->name('check-ins.index');
                // A copy of everything this gym holds about me (ADR 0049).
                Route::get('my-data', MyDataController::class)
                    ->middleware('throttle:3,60')
                    ->name('my-data');
                Route::get('notifications', [MyNotificationController::class, 'index'])->name('notifications.index');
                Route::post('notifications/read-all', [MyNotificationController::class, 'readAll'])->name('notifications.read-all');
                Route::post('notifications/{notification}/read', [MyNotificationController::class, 'read'])
                    ->whereUuid('notification')
                    ->name('notifications.read');
                Route::get('announcements/{announcement}', [MyAnnouncementController::class, 'show'])
                    ->whereNumber('announcement')
                    ->name('announcements.show');
                Route::get('notification-preferences', [MyNotificationPreferenceController::class, 'show'])
                    ->name('notification-preferences.show');
                Route::patch('notification-preferences', [MyNotificationPreferenceController::class, 'update'])
                    ->name('notification-preferences.update');
                Route::get('payments/{payment}', [MyPaymentController::class, 'show'])
                    ->whereNumber('payment')
                    ->name('payments.show');
                Route::post('memberships/{membership}/payment-link', [MyPaymentLinkController::class, 'store'])
                    ->whereNumber('membership')
                    ->name('memberships.payment-link.store');
                Route::post('memberships/{membership}/freezes', [MyFreezeController::class, 'store'])
                    ->whereNumber('membership')
                    ->name('memberships.freezes.store');
                Route::post('memberships/{membership}/freezes/{freeze}/end', [MyFreezeController::class, 'end'])
                    ->whereNumber(['membership', 'freeze'])
                    ->name('memberships.freezes.end');
                Route::get('payment-links/{payment_link}', [MyPaymentLinkController::class, 'show'])
                    ->whereNumber('payment_link')
                    ->name('payment-links.show');
                Route::post('payment-links/{payment_link}/check', [MyPaymentLinkController::class, 'check'])
                    ->whereNumber('payment_link')
                    ->middleware('throttle:10,1')
                    ->name('payment-links.check');
                // Group classes (ADR 0055).
                Route::get('classes', [MyClassesController::class, 'index'])->name('classes.index');
                Route::post('classes/{group_class}/book', [MyClassesController::class, 'book'])
                    ->whereNumber('group_class')
                    ->middleware('throttle:20,1')
                    ->name('classes.book');
                Route::get('class-bookings', [MyClassesController::class, 'bookings'])->name('class-bookings.index');
                Route::post('class-bookings/{class_booking}/cancel', [MyClassesController::class, 'cancel'])
                    ->whereNumber('class_booking')
                    ->name('class-bookings.cancel');
                // Promo codes given to the member alone (ADR 0061).
                Route::get('promo-codes', [MyPromoCodesController::class, 'index'])->name('promo-codes.index');
                // Refer a friend: my code, what each side gets and how my friends went (ADR 0076).
                Route::get('referrals', [MyReferralsController::class, 'show'])->name('referrals.show');
                // Invoices the gym raised to the member (ADR 0071).
                Route::get('invoices', [MyInvoicesController::class, 'index'])->name('invoices.index');
                Route::get('invoices/{invoice}', [MyInvoicesController::class, 'show'])
                    ->whereNumber('invoice')
                    ->name('invoices.show');
                Route::post('invoices/{invoice}/payment-link', [MyInvoicesController::class, 'pay'])
                    ->whereNumber('invoice')
                    ->name('invoices.payment-link.store');
                // Body measurements and goals (ADR 0074).
                Route::get('progress', [MyProgressController::class, 'show'])->name('progress.show');
                Route::get('measurements', [MyProgressController::class, 'measurements'])->name('measurements.index');
                Route::post('measurements', [MyProgressController::class, 'record'])
                    ->middleware('throttle:30,1')
                    ->name('measurements.store');
                Route::delete('measurements/{measurement}', [MyProgressController::class, 'destroy'])
                    ->whereNumber('measurement')
                    ->name('measurements.destroy');
                Route::get('goals', [MyProgressController::class, 'goals'])->name('goals.index');
                Route::post('goals', [MyProgressController::class, 'setGoal'])->name('goals.store');
                Route::post('goals/{goal}/stop', [MyProgressController::class, 'stopGoal'])
                    ->whereNumber('goal')
                    ->name('goals.stop');
                // Class passes (ADR 0057).
                Route::get('class-pass-types', [MyClassPassesController::class, 'types'])->name('class-pass-types.index');
                Route::post('class-pass-types/{class_pass_type}/purchase', [MyClassPassesController::class, 'buy'])
                    ->whereNumber('class_pass_type')
                    ->middleware('throttle:10,1')
                    ->name('class-pass-types.purchase.store');
                Route::get('class-passes', [MyClassPassesController::class, 'index'])->name('class-passes.index');
                Route::post('class-passes/{class_pass}/payment-link', [MyClassPassesController::class, 'pay'])
                    ->whereNumber('class_pass')
                    ->name('class-passes.payment-link.store');
                // Personal training (ADR 0052).
                Route::get('training', [MyTrainingController::class, 'index'])->name('training.index');
                Route::get('training/{training_pack}', [MyTrainingController::class, 'show'])
                    ->whereNumber('training_pack')
                    ->name('training.show');
                Route::post('training/{training_pack}/sessions', [MyTrainingController::class, 'ask'])
                    ->whereNumber('training_pack')
                    ->middleware('throttle:20,1')
                    ->name('training.sessions.store');
                Route::get('training/{training_pack}/free-times', [MyTrainingController::class, 'freeTimes'])
                    ->whereNumber('training_pack')
                    ->name('training.free-times');
                Route::post('training/{training_pack}/payment-link', [MyTrainingController::class, 'pay'])
                    ->whereNumber('training_pack')
                    ->name('training.payment-link.store');
                Route::get('training-packages', [MyTrainingPurchaseController::class, 'index'])->name('training-packages.index');
                Route::post('training-packages/{training_package}/purchase', [MyTrainingPurchaseController::class, 'store'])
                    ->whereNumber('training_package')
                    ->middleware('throttle:10,1')
                    ->name('training-packages.purchase.store');
                Route::post('training-sessions/{training_session}/cancel', [MyTrainingController::class, 'cancel'])
                    ->whereNumber('training_session')
                    ->name('training-sessions.cancel');
                Route::post('access-credential', [MyAccessCredentialController::class, 'store'])
                    ->middleware('throttle:10,1')
                    ->name('access-credential.store');
                Route::get('access-credential', [MyAccessCredentialController::class, 'show'])
                    ->name('access-credential.show');
            });

        Route::prefix('organizations/{organization}')
            ->middleware('organization')
            ->name('organizations.')
            ->group(function (): void {
                Route::get('dashboard', DashboardController::class)->name('dashboard');
                Route::get('reports/payments', [ReportController::class, 'payments'])->name('reports.payments');
                Route::get('reports/money-log', [ReportController::class, 'moneyLog'])->name('reports.money-log');
                Route::get('money-log', [MoneyLogController::class, 'index'])->name('money-log.index');
                Route::get('reports/takings-by-staff', [ReportController::class, 'takingsByStaff'])->name('reports.takings-by-staff');
                Route::get('reports/memberships', [ReportController::class, 'memberships'])->name('reports.memberships');
                Route::get('reports/discounts', [ReportController::class, 'discounts'])->name('reports.discounts');
                Route::get('reports/check-ins', [ReportController::class, 'checkIns'])->name('reports.check-ins');
                Route::get('reports/members', [ReportController::class, 'members'])->name('reports.members');
                Route::get('reports/leads', [ReportController::class, 'leads'])->name('reports.leads');
                Route::get('reports/referrals', [ReportController::class, 'referrals'])->name('reports.referrals');
                Route::get('reports/staff-hours', [ReportController::class, 'staffHours'])->name('reports.staff-hours');
                Route::get('reports/members-who-owe', [ReportController::class, 'membersWhoOwe'])->name('reports.members-who-owe');
                Route::get('reports/overdue-invoices', [ReportController::class, 'overdueInvoices'])->name('reports.overdue-invoices');
                Route::get('reports/late-parts', [ReportController::class, 'lateParts'])->name('reports.late-parts');
                Route::get('reports/shop-sales', [ReportController::class, 'shopSales'])->name('reports.shop-sales');
                Route::get('reports/stock', [ReportController::class, 'stock'])->name('reports.stock');
                Route::get('reports/lapsed-members', [ReportController::class, 'lapsedMembers'])->name('reports.lapsed-members');
                Route::get('reports/daily-closing', [ReportController::class, 'dailyClosing'])->name('reports.daily-closing');
                Route::get('insights/{insight}', [InsightController::class, 'show'])->name('insights.show');
                Route::get('reports/insights/{insight}', [InsightController::class, 'download'])->name('reports.insights');
                Route::get('notifications', [StaffNotificationController::class, 'index'])->name('notifications.index');
                Route::post('notifications/read-all', [StaffNotificationController::class, 'readAll'])->name('notifications.read-all');
                Route::get('notification-preferences', [StaffNotificationPreferenceController::class, 'show'])
                    ->name('notification-preferences.show');
                Route::patch('notification-preferences', [StaffNotificationPreferenceController::class, 'update'])
                    ->name('notification-preferences.update');
                Route::post('notifications/{notification}/read', [StaffNotificationController::class, 'read'])
                    ->whereUuid('notification')
                    ->name('notifications.read');
                Route::apiResource('branches', BranchController::class)->only(['index', 'store', 'show', 'update']);
                Route::get('branches/{branch}/opening-hours', [BranchOpeningHoursController::class, 'show'])
                    ->name('branches.opening-hours.show');
                // Numbers of a branch's own (ADR 0087).
                Route::get('branches/{branch}/rules', [BranchRulesController::class, 'show'])->name('branches.rules.show');
                Route::patch('branches/{branch}/rules', [BranchRulesController::class, 'update'])->name('branches.rules.update');
                Route::apiResource('branch-closures', BranchClosureController::class)->only(['index', 'store', 'destroy']);
                // Ethiopia's public holidays (ADR 0051).
                Route::get('holidays', [HolidayController::class, 'index'])->name('holidays.index');
                Route::put('branches/{branch}/opening-hours', [BranchOpeningHoursController::class, 'update'])
                    ->name('branches.opening-hours.update');
                Route::apiResource('members', MemberController::class);
                Route::apiResource('plans', PlanController::class);
                Route::apiResource('discount-groups', DiscountGroupController::class)
                    ->only(['index', 'store', 'show', 'update'])
                    ->withTrashed(['show']);
                Route::post('discount-groups/{discount_group}/archive', [DiscountGroupController::class, 'archive'])
                    ->name('discount-groups.archive');
                Route::post('discount-groups/{discount_group}/restore', [DiscountGroupController::class, 'restore'])
                    ->withTrashed()
                    ->name('discount-groups.restore');
                Route::put('members/{member}/discount-group', [MemberDiscountGroupController::class, 'update'])
                    ->name('members.discount-group.update');
                Route::delete('members/{member}/discount-group', [MemberDiscountGroupController::class, 'destroy'])
                    ->name('members.discount-group.destroy');
                // One offer to many members, each their own code (ADR 0062).
                Route::post('promo-code-offers', [PromoCodeOfferController::class, 'store'])
                    ->middleware('throttle:10,1')
                    ->name('promo-code-offers.store');
                // Saved audiences, the Members list's filters under a name (ADR 0065).
                Route::apiResource('audiences', AudienceController::class)->only(['index', 'store', 'show', 'update'])->withTrashed(['show']);
                Route::post('audiences/{audience}/archive', [AudienceController::class, 'archive'])
                    ->name('audiences.archive');
                Route::post('audiences/{audience}/restore', [AudienceController::class, 'restore'])
                    ->withTrashed()
                    ->name('audiences.restore');
                // Offers and announcements repeating to a saved audience (ADR 0066).
                Route::apiResource('repeating-offers', RepeatingOfferController::class)->only(['index', 'store', 'show', 'update']);
                Route::post('repeating-offers/{repeating_offer}/stop', [RepeatingOfferController::class, 'stop'])
                    ->name('repeating-offers.stop');
                Route::apiResource('repeating-announcements', RepeatingAnnouncementController::class)->only(['index', 'store', 'show', 'update']);
                Route::post('repeating-announcements/{repeating_announcement}/stop', [RepeatingAnnouncementController::class, 'stop'])
                    ->name('repeating-announcements.stop');
                // An offer to many members scheduled for later (ADR 0064).
                Route::apiResource('scheduled-offers', ScheduledOfferController::class)->only(['index', 'store', 'show', 'update']);
                Route::post('scheduled-offers/{scheduled_offer}/cancel', [ScheduledOfferController::class, 'cancel'])
                    ->name('scheduled-offers.cancel');
                // A promo code for one member only (ADR 0061).
                Route::post('members/{member}/promo-codes', [MemberPromoCodeController::class, 'store'])
                    ->name('members.promo-codes.store');
                Route::put('members/{member}/photo', [MemberPhotoController::class, 'update'])
                    ->middleware('throttle:30,1')
                    ->name('members.photo.update');
                Route::delete('members/{member}/photo', [MemberPhotoController::class, 'destroy'])
                    ->name('members.photo.destroy');
                // A member's body measurements and goals (ADR 0074).
                Route::get('members/{member}/progress', [MemberProgressController::class, 'show'])->name('members.progress.show');
                Route::get('members/{member}/measurements', [MemberProgressController::class, 'measurements'])->name('members.measurements.index');
                Route::post('members/{member}/measurements', [MemberProgressController::class, 'record'])->name('members.measurements.store');
                Route::delete('measurements/{measurement}', [MemberProgressController::class, 'destroy'])->name('measurements.destroy');
                Route::get('members/{member}/goals', [MemberProgressController::class, 'goals'])->name('members.goals.index');
                Route::post('members/{member}/goals', [MemberProgressController::class, 'setGoal'])->name('members.goals.store');
                Route::post('progress-goals/{progress_goal}/stop', [MemberProgressController::class, 'stopGoal'])->name('progress-goals.stop');
                // A copy of a member's data, for them to keep (ADR 0049).
                Route::get('members/{member}/data', MemberDataController::class)
                    ->middleware('throttle:10,1')
                    ->name('members.data');
                Route::apiResource('promo-codes', PromoCodeController::class)
                    ->only(['index', 'store', 'show', 'update'])
                    ->withTrashed(['show']);
                Route::post('promo-codes/{promo_code}/archive', [PromoCodeController::class, 'archive'])
                    ->name('promo-codes.archive');
                Route::post('promo-codes/{promo_code}/restore', [PromoCodeController::class, 'restore'])
                    ->withTrashed()
                    ->name('promo-codes.restore');
                Route::apiResource('members.memberships', MembershipController::class)
                    ->only(['index', 'store', 'show'])
                    ->shallow();
                Route::post('memberships/{membership}/cancellation', [MembershipCancellationController::class, 'store'])
                    ->name('memberships.cancellation.store');
                // Changing to another plan: what it comes to, and making it (ADR 0078).
                Route::get('memberships/{membership}/plan-change', [PlanChangeController::class, 'show'])
                    ->name('memberships.plan-change.show');
                Route::post('memberships/{membership}/plan-change', [PlanChangeController::class, 'store'])
                    ->name('memberships.plan-change.store');
                Route::post('memberships/{membership}/freezes', [MembershipFreezeController::class, 'store'])
                    ->name('memberships.freezes.store');
                Route::post('memberships/{membership}/freezes/{freeze}/end', [MembershipFreezeController::class, 'end'])
                    ->name('memberships.freezes.end')
                    ->scopeBindings();
                Route::post('memberships/{membership}/payments', [PaymentController::class, 'store'])
                    ->name('memberships.payments.store');
                Route::post('memberships/{membership}/refunds', [RefundController::class, 'store'])
                    ->name('memberships.refunds.store');
                // Paying what is owed in parts (ADR 0077).
                Route::post('memberships/{membership}/agreement', [PaymentAgreementController::class, 'store'])->name('memberships.agreement.store');
                Route::post('memberships/{membership}/agreement/end', [PaymentAgreementController::class, 'end'])->name('memberships.agreement.end');
                Route::post('training-packs/{training_pack}/agreement', [PaymentAgreementController::class, 'storeForTraining'])->name('training-packs.agreement.store');
                Route::post('training-packs/{training_pack}/agreement/end', [PaymentAgreementController::class, 'endForTraining'])->name('training-packs.agreement.end');
                Route::post('class-passes/{class_pass}/agreement', [PaymentAgreementController::class, 'storeForClassPass'])->name('class-passes.agreement.store');
                Route::post('class-passes/{class_pass}/agreement/end', [PaymentAgreementController::class, 'endForClassPass'])->name('class-passes.agreement.end');
                Route::apiResource('payments', PaymentController::class)->only(['index', 'show']);
                Route::post('payments/{payment}/void', [PaymentController::class, 'void'])
                    ->name('payments.void');
                // End-of-shift cash counts (ADR 0046).
                Route::get('cash-counts/expected', [CashCountController::class, 'expected'])->name('cash-counts.expected');
                Route::apiResource('cash-counts', CashCountController::class)->only(['index', 'store']);
                // The price list of charges for invoices (ADR 0071).
                Route::get('charges', [ChargeController::class, 'index'])->name('charges.index');
                // Invoices raised to members, and their payments and links (ADR 0071).
                Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
                Route::post('invoices', [InvoiceController::class, 'store'])->name('invoices.store');
                Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
                Route::post('invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->name('invoices.cancel');
                Route::post('invoices/{invoice}/payments', [PaymentController::class, 'storeForInvoice'])->name('invoices.payments.store');
                Route::post('invoices/{invoice}/payment-link', [PaymentLinkController::class, 'storeForInvoice'])->name('invoices.payment-link.store');
                // People who asked about joining, their follow-ups and trials (ADR 0075).
                Route::apiResource('leads', LeadController::class)->only(['index', 'store', 'show', 'update']);
                Route::post('leads/{lead}/notes', [LeadController::class, 'note'])->name('leads.notes.store');
                Route::post('leads/{lead}/trial', [LeadController::class, 'trial'])->name('leads.trial.store');
                Route::post('leads/{lead}/lost', [LeadController::class, 'lose'])->name('leads.lost');
                Route::post('leads/{lead}/reopen', [LeadController::class, 'reopen'])->name('leads.reopen');
                // The desk shop: products, stock and sales (ADR 0073).
                Route::get('products', [ProductController::class, 'index'])->name('products.index');
                Route::get('stock', [StockController::class, 'index'])->name('stock.index');
                Route::post('stock/deliveries', [StockController::class, 'deliveries'])->name('stock.deliveries.store');
                Route::post('stock/counts', [StockController::class, 'counts'])->name('stock.counts.store');
                Route::apiResource('shop-sales', ShopSaleController::class)->only(['index', 'store', 'show']);
                Route::post('shop-sales/{shop_sale}/void', [ShopSaleController::class, 'void'])->name('shop-sales.void');
                // Invoices raised again every month or week (ADR 0072).
                Route::apiResource('repeating-invoices', RepeatingInvoiceController::class)->only(['index', 'store', 'show', 'update']);
                Route::post('repeating-invoices/{repeating_invoice}/stop', [RepeatingInvoiceController::class, 'stop'])->name('repeating-invoices.stop');
                // Cash handed over from a drawer or banked (ADR 0070).
                Route::apiResource('cash-handovers', CashHandoverController::class)->only(['index', 'store', 'show']);
                Route::post('cash-handovers/{cash_handover}/confirm', [CashHandoverController::class, 'confirm'])->name('cash-handovers.confirm');
                Route::post('cash-handovers/{cash_handover}/cancel', [CashHandoverController::class, 'cancel'])->name('cash-handovers.cancel');
                Route::post('cash-counts/{cash_count}/check', [CashCountController::class, 'check'])->name('cash-counts.check');
                // What the gym spends (ADR 0047).
                // Group classes (ADR 0055).
                Route::get('class-types', [ClassesController::class, 'types'])->name('class-types.index');
                Route::get('class-schedules', [ClassesController::class, 'schedules'])->name('class-schedules.index');
                Route::post('class-schedules', [ClassesController::class, 'addSchedule'])->name('class-schedules.store');
                Route::post('class-schedules/{class_schedule}/stop', [ClassesController::class, 'stopSchedule'])->name('class-schedules.stop');
                Route::get('group-classes', [ClassesController::class, 'index'])->name('group-classes.index');
                Route::post('group-classes', [ClassesController::class, 'store'])->name('group-classes.store');
                Route::get('group-classes/{group_class}', [ClassesController::class, 'show'])->name('group-classes.show');
                Route::patch('group-classes/{group_class}', [ClassesController::class, 'update'])->name('group-classes.update');
                Route::post('group-classes/{group_class}/cancel', [ClassesController::class, 'cancel'])->name('group-classes.cancel');
                Route::post('group-classes/{group_class}/bookings', [ClassesController::class, 'book'])->name('group-classes.bookings.store');
                Route::post('group-classes/{group_class}/mark-rest-no-show', [ClassesController::class, 'markTheRestNoShow'])->name('group-classes.mark-rest-no-show');
                Route::post('class-bookings/{class_booking}/cancel', [ClassesController::class, 'cancelBooking'])->name('class-bookings.cancel');
                Route::post('class-bookings/{class_booking}/mark', [ClassesController::class, 'mark'])->name('class-bookings.mark');
                // Class passes (ADR 0057).
                Route::get('class-pass-types', [ClassPassController::class, 'types'])->name('class-pass-types.index');
                Route::get('class-passes', [ClassPassController::class, 'index'])->name('class-passes.index');
                Route::post('class-passes', [ClassPassController::class, 'store'])->name('class-passes.store');
                Route::get('class-passes/{class_pass}', [ClassPassController::class, 'show'])->name('class-passes.show');
                Route::post('class-passes/{class_pass}/cancel', [ClassPassController::class, 'cancel'])->name('class-passes.cancel');
                Route::post('class-passes/{class_pass}/payments', [PaymentController::class, 'storeForClassPass'])->name('class-passes.payments.store');
                Route::post('class-passes/{class_pass}/refunds', [RefundController::class, 'storeForClassPass'])->name('class-passes.refunds.store');
                Route::post('class-passes/{class_pass}/payment-link', [PaymentLinkController::class, 'storeForClassPass'])->name('class-passes.payment-link.store');
                // Personal training (ADR 0052).
                Route::get('training-packages', [TrainingController::class, 'packages'])->name('training-packages.index');
                Route::get('training-packs', [TrainingController::class, 'index'])->name('training-packs.index');
                Route::post('training-packs', [TrainingController::class, 'store'])->name('training-packs.store');
                Route::get('training-packs/{training_pack}', [TrainingController::class, 'show'])->name('training-packs.show');
                Route::post('training-packs/{training_pack}/cancel', [TrainingController::class, 'cancel'])->name('training-packs.cancel');
                Route::post('training-packs/{training_pack}/payments', [PaymentController::class, 'storeForTraining'])->name('training-packs.payments.store');
                Route::post('training-packs/{training_pack}/refunds', [RefundController::class, 'storeForTraining'])->name('training-packs.refunds.store');
                Route::post('training-packs/{training_pack}/payment-link', [PaymentLinkController::class, 'storeForTraining'])->name('training-packs.payment-link.store');
                Route::post('training-packs/{training_pack}/sessions', [TrainingSessionController::class, 'store'])->name('training-packs.sessions.store');
                Route::get('training-packs/{training_pack}/free-times', [TrainingController::class, 'freeTimes'])->name('training-packs.free-times');
                Route::get('trainers/{trainer}/hours', [TrainerHoursController::class, 'show'])->name('trainers.hours.show');
                Route::put('trainers/{trainer}/hours', [TrainerHoursController::class, 'update'])->name('trainers.hours.update');
                Route::get('trainer-time-off', [TrainerHoursController::class, 'timeOff'])->name('trainer-time-off.index');
                Route::post('trainer-time-off', [TrainerHoursController::class, 'addTimeOff'])->name('trainer-time-off.store');
                Route::delete('trainer-time-off/{time_off}', [TrainerHoursController::class, 'removeTimeOff'])->name('trainer-time-off.destroy');
                Route::get('training-sessions', [TrainingSessionController::class, 'index'])->name('training-sessions.index');
                // The rota, clocking in and hours (ADR 0079).
                Route::get('rota', [RotaController::class, 'index'])->name('rota.index');
                Route::get('my-shifts', [RotaController::class, 'mine'])->name('my-shifts.index');
                Route::get('staff/{staff}/week', [RotaController::class, 'week'])->name('staff.week.show');
                Route::put('staff/{staff}/week', [RotaController::class, 'setWeek'])->name('staff.week.update');
                Route::put('staff/{staff}/shifts', [RotaController::class, 'setDay'])->name('staff.shifts.update');
                Route::post('staff/{staff}/time-off', [RotaController::class, 'addTimeOff'])->name('staff.time-off.store');
                Route::delete('staff-time-off/{time_off}', [RotaController::class, 'removeTimeOff'])->name('staff-time-off.destroy');
                Route::get('leave', [LeaveController::class, 'index'])->name('leave.index');
                Route::get('leave/mine', [LeaveController::class, 'mine'])->name('leave.mine');
                Route::put('staff/{staff}/leave', [LeaveController::class, 'update'])->name('staff.leave.update');
                Route::get('leave-requests', [LeaveRequestController::class, 'index'])->name('leave-requests.index');
                Route::post('leave-requests', [LeaveRequestController::class, 'store'])->name('leave-requests.store');
                Route::get('leave-requests/{leave_request}', [LeaveRequestController::class, 'show'])->name('leave-requests.show');
                Route::post('leave-requests/{leave_request}/withdraw', [LeaveRequestController::class, 'withdraw'])->name('leave-requests.withdraw');
                Route::post('leave-requests/{leave_request}/approve', [LeaveRequestController::class, 'approve'])->name('leave-requests.approve');
                Route::post('leave-requests/{leave_request}/refuse', [LeaveRequestController::class, 'refuse'])->name('leave-requests.refuse');
                Route::get('shifts/{shift}/colleagues', [ShiftSwapController::class, 'colleagues'])->name('shifts.colleagues');
                Route::get('shift-swaps', [ShiftSwapController::class, 'index'])->name('shift-swaps.index');
                Route::post('shift-swaps', [ShiftSwapController::class, 'store'])->name('shift-swaps.store');
                Route::post('shift-swaps/{shift_swap}/accept', [ShiftSwapController::class, 'accept'])->name('shift-swaps.accept');
                Route::post('shift-swaps/{shift_swap}/decline', [ShiftSwapController::class, 'decline'])->name('shift-swaps.decline');
                Route::post('shift-swaps/{shift_swap}/withdraw', [ShiftSwapController::class, 'withdraw'])->name('shift-swaps.withdraw');
                Route::post('shift-swaps/{shift_swap}/approve', [ShiftSwapController::class, 'approve'])->name('shift-swaps.approve');
                Route::post('shift-swaps/{shift_swap}/refuse', [ShiftSwapController::class, 'refuse'])->name('shift-swaps.refuse');
                Route::post('shifts/{shift}/take-off', [RotaController::class, 'takeOff'])->name('shifts.take-off');
                Route::post('shifts/{shift}/undo', [RotaController::class, 'undo'])->name('shifts.undo');
                Route::get('clock-in', [ClockInController::class, 'mine'])->name('clock-in.show');
                Route::post('clock-in', [ClockInController::class, 'in'])->middleware('throttle:30,1')->name('clock-in.store');
                Route::post('clock-out', [ClockInController::class, 'out'])->middleware('throttle:30,1')->name('clock-out.store');
                Route::get('staff-in-now', [ClockInController::class, 'inNow'])->name('staff-in-now.index');
                Route::get('clock-ins', [ClockInController::class, 'index'])->name('clock-ins.index');
                Route::post('clock-ins', [ClockInController::class, 'store'])->name('clock-ins.store');
                Route::patch('clock-ins/{clock_in}', [ClockInController::class, 'update'])->name('clock-ins.update');
                Route::post('clock-ins/{clock_in}/remove', [ClockInController::class, 'remove'])->name('clock-ins.remove');
                Route::get('staff-hours', [StaffHoursController::class, 'index'])->name('staff-hours.index');
                Route::get('staff-hours/mine', [StaffHoursController::class, 'mine'])->name('staff-hours.mine');
                // Staff pay (ADR 0080). Someone who left still shows in the month they left.
                Route::get('staff-pay', [StaffPayController::class, 'index'])->name('staff-pay.index');
                Route::get('staff-pay/{staff}', [StaffPayController::class, 'show'])->withTrashed()->name('staff-pay.show');
                Route::post('staff-pay/{staff}/approve', [StaffPayController::class, 'approve'])->withTrashed()->name('staff-pay.approve');
                Route::post('staff-pay/{staff}/mark-paid', [StaffPayController::class, 'markPaid'])->withTrashed()->name('staff-pay.mark-paid');
                Route::get('my-pay', [StaffPayController::class, 'mine'])->name('my-pay.index');
                // The bank account pay goes to (ADR 0086).
                Route::get('my-pay/account', [PayAccountController::class, 'mine'])->name('my-pay.account.show');
                Route::put('my-pay/account', [PayAccountController::class, 'enter'])->middleware('throttle:10,1')->name('my-pay.account.update');
                Route::delete('my-pay/account', [PayAccountController::class, 'remove'])->name('my-pay.account.destroy');
                Route::get('pay-accounts', [PayAccountController::class, 'index'])->name('pay-accounts.index');
                Route::post('pay-accounts/{pay_account}/confirm', [PayAccountController::class, 'confirm'])->name('pay-accounts.confirm');
                Route::post('pay-accounts/{pay_account}/refuse', [PayAccountController::class, 'refuse'])->name('pay-accounts.refuse');
                foreach (['done' => 'done', 'no-show' => 'noShow', 'confirm' => 'confirm', 'decline' => 'decline', 'cancel' => 'cancel'] as $path => $method) {
                    Route::post("training-sessions/{training_session}/{$path}", [TrainingSessionController::class, $method])->name("training-sessions.{$path}");
                }
                Route::get('trainer-pay', [TrainerPayController::class, 'index'])->name('trainer-pay.index');
                Route::get('trainer-pay/mine', [TrainerPayController::class, 'mine'])->name('trainer-pay.mine');
                Route::get('expense-categories', [ExpenseCategoryController::class, 'index'])->name('expense-categories.index');
                Route::apiResource('expenses', ExpenseController::class)->only(['index', 'store', 'show']);
                Route::post('expenses/{expense}/receipt', [ExpenseController::class, 'receipt'])
                    ->middleware('throttle:30,1')
                    ->name('expenses.receipt');
                Route::post('expenses/{expense}/void', [ExpenseController::class, 'void'])->name('expenses.void');
                Route::apiResource('repeating-expenses', RepeatingExpenseController::class)->only(['index', 'store']);
                Route::post('repeating-expenses/{repeating_expense}/stop', [RepeatingExpenseController::class, 'stop'])
                    ->name('repeating-expenses.stop');
                Route::apiSingleton('chapa-account', ChapaAccountController::class)->destroyable();
                Route::apiSingleton('settings', OrganizationSettingsController::class);
                Route::post('memberships/{membership}/payment-links', [PaymentLinkController::class, 'store'])
                    ->name('memberships.payment-links.store');
                Route::apiResource('payment-links', PaymentLinkController::class)->only(['index', 'show']);
                Route::post('payment-links/{payment_link}/cancel', [PaymentLinkController::class, 'cancel'])
                    ->name('payment-links.cancel');
                Route::post('payment-links/{payment_link}/check', [PaymentLinkController::class, 'check'])
                    ->name('payment-links.check');
                Route::post('payment-links/{payment_link}/refunded', [PaymentLinkController::class, 'refunded'])
                    ->name('payment-links.refunded');
                Route::post('payment-links/{payment_link}/sms', [PaymentLinkController::class, 'sms'])
                    ->name('payment-links.sms');
                Route::get('check-ins', [CheckInController::class, 'index'])
                    ->name('check-ins.index');
                Route::post('check-ins/scan', [CheckInController::class, 'scan'])
                    ->name('check-ins.scan');
                // Offline scanning in the staff app (ADR 0038).
                Route::get('door-list', [DoorListController::class, 'show'])
                    ->middleware('throttle:30,1')
                    ->name('door-list.show');
                Route::get('door-list/public-key', [DoorListController::class, 'publicKey'])
                    ->name('door-list.public-key');
                Route::post('check-ins/offline', [OfflineCheckInController::class, 'store'])
                    ->middleware('throttle:30,1')
                    ->name('check-ins.offline.store');
                Route::post('members/{member}/check-ins', [CheckInController::class, 'store'])
                    ->name('members.check-ins.store');
                Route::apiResource('staff', StaffController::class)->parameters(['staff' => 'staff']);
                Route::post('staff/{staff}/restore', [StaffController::class, 'restore'])
                    ->withTrashed()
                    ->name('staff.restore');
                Route::post('staff/{staff}/invite', [StaffController::class, 'invite'])
                    ->middleware('throttle:5,1')
                    ->name('staff.invite');
                Route::apiResource('announcements', AnnouncementController::class)->only(['index', 'store', 'update']);
                Route::post('announcements/{announcement}/cancel', [AnnouncementController::class, 'cancel'])
                    ->name('announcements.cancel');
            });
    });
});
