<?php

use App\Http\Controllers\ClosedGymData;
use App\Http\Controllers\EndSupportVisitController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\JoinController;
use App\Http\Controllers\PlatformBillController;
use App\Http\Controllers\Staff\ForgotStaffPasswordController;
use App\Http\Controllers\Staff\StaffPasswordController;
use Illuminate\Support\Facades\Route;

// Who opens the bare address is staff; members have their app and their gym's own page.
Route::redirect('/', '/staff');

// Says only whether the system is well, for a service outside to watch (ADR 0084).
Route::get('health', HealthController::class)->withoutMiddleware('web')->middleware('throttle:60,1')->name('health');

// Where Chapa sends a member after paying: back to the app, which has the API confirm the payment (ADR 0022).
Route::view('payments/returned', 'payments.returned')->name('payments.returned');

// A gym's public sign-up page, whose sign-ups become leads (ADR 0075). The controller allows
// five sign-ups an hour from each IP address; this stops floods of anything else.
Route::get('join/{gym:slug}', [JoinController::class, 'show'])->name('join');
Route::post('join/{gym:slug}', [JoinController::class, 'store'])
    ->middleware('throttle:30,1')
    ->name('join.store');

// The platform's invoice to a gym, to read or print, for platform admins and the gym's owners (ADR 0045).
Route::get('platform-bill/invoices/{invoice}', [PlatformBillController::class, 'show'])
    ->whereNumber('invoice')
    ->name('platform-bill.invoice');

// A platform admin ends their support visit to a gym's staff panel (ADR 0048).
Route::post('support-access/end', EndSupportVisitController::class)->name('support-access.end');

// A closed gym's owners download its data until it is erased (ADR 0048).
Route::get('closed-gym/{gym}/{file}', ClosedGymData::class)
    ->middleware('throttle:30,1')
    ->name('closed-gym.download');

// Staff set their password from a link sent by SMS, and ask for one when they forget it (ADR 0019).
Route::prefix('password')->name('staff.password.')->group(function (): void {
    Route::get('forgot', [ForgotStaffPasswordController::class, 'create'])->name('forgot');
    Route::post('forgot', [ForgotStaffPasswordController::class, 'store'])
        ->middleware('throttle:password-links')
        ->name('send');
    Route::get('saved', [StaffPasswordController::class, 'done'])->name('done');
    Route::get('{token}', [StaffPasswordController::class, 'edit'])->name('edit');
    Route::post('{token}', [StaffPasswordController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('update');
});
