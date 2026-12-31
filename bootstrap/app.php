<?php

use App\Domains\Announcements\Exceptions\AnnouncementRefused;
use App\Domains\Attendance\DoorList\Exceptions\DoorListNotSetUp;
use App\Domains\Billing\Chapa\Exceptions\ChapaRequestFailed;
use App\Domains\Billing\Exceptions\AgreementRefused;
use App\Domains\Billing\Exceptions\CashCountRefused;
use App\Domains\Billing\Exceptions\CashHandoverRefused;
use App\Domains\Billing\Exceptions\ExpenseRefused;
use App\Domains\Billing\Exceptions\FeeRefused;
use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Exceptions\ShopSaleRefused;
use App\Domains\Billing\Exceptions\StockRefused;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Members\Exceptions\MemberPhotoRefused;
use App\Domains\Memberships\Exceptions\LeadRefused;
use App\Domains\Memberships\Exceptions\MembershipRefused;
use App\Domains\Memberships\Exceptions\PromoCodeRefused;
use App\Domains\Memberships\Exceptions\ReferralRefused;
use App\Domains\Memberships\Exceptions\ScheduledOfferRefused;
use App\Domains\Organizations\Exceptions\BranchClosureRefused;
use App\Domains\Organizations\Exceptions\GymSuspended;
use App\Domains\Organizations\Exceptions\StaffRefused;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Shifts\Exceptions\ClockInRefused;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Training\Exceptions\ProgressRefused;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Http\Middleware\ActAsMember;
use App\Http\Middleware\ActAsOrganization;
use App\Http\Middleware\AddSecurityHeaders;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Sentry\Laravel\Integration;
use Sentry\State\Scope;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function Sentry\configureScope;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'organization' => ActAsOrganization::class,
            'member' => ActAsMember::class,
        ]);

        $middleware->append(AddSecurityHeaders::class);

        // Pick the organization before route-model binding, so bound models are scoped to it.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: ActAsOrganization::class,
        );
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: ActAsMember::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // One answer for every missing API record, without model class names in it.
        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Not found.'], 404);
            }
        });

        // A payment that another desk's payment made too large gets the same
        // answer as one the request refused.
        $exceptions->map(fn (PaymentRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // Cash that can't be handed over, confirmed or cancelled as asked (ADR 0070).
        $exceptions->map(fn (CashHandoverRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A cash count that can't be closed or checked (ADR 0046).
        $exceptions->map(fn (CashCountRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // An offer for later that can't be scheduled or changed as asked (ADR 0064).
        $exceptions->map(fn (ScheduledOfferRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // An expense the staff member may not record, or a receipt refused (ADR 0047).
        $exceptions->map(fn (ExpenseRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A sale, freeze or cancellation the membership rules refuse.
        $exceptions->map(fn (MembershipRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A lead added or followed up against its rules, or a trial refused (ADR 0075).
        $exceptions->map(fn (LeadRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // Someone who can't be recorded as sent by a member (ADR 0076).
        $exceptions->map(fn (ReferralRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A promo code that can't be used for this member and plan today (ADR 0030).
        $exceptions->map(fn (PromoCodeRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // An announcement the gym's rules don't allow (ADR 0023).
        $exceptions->map(fn (AnnouncementRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A staff change that would leave the gym without an owner (ADR 0019).
        $exceptions->map(fn (StaffRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A closure in the past, too long, or over another (ADR 0037).
        $exceptions->map(fn (BranchClosureRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A photo that isn't an image that can be read, or is too small (ADR 0036).
        $exceptions->map(fn (MemberPhotoRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A change to the rota it refuses, or a clock-in (ADR 0079).
        $exceptions->map(fn (ShiftRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        $exceptions->map(fn (ClockInRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // Something staff pay refuses (ADR 0080).
        $exceptions->map(fn (PayRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // Training a sale, booking or session change refuses (ADR 0052).
        $exceptions->map(fn (TrainingRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // An invoice raised or cancelled against its rules (ADR 0071).
        $exceptions->map(fn (FeeRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));
        $exceptions->map(fn (InvoiceRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // Parts agreed, or an agreement ended, against the rules (ADR 0077).
        $exceptions->map(fn (AgreementRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A desk shop sale, or its voiding, the rules refuse (ADR 0073).
        $exceptions->map(fn (ShopSaleRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A delivery, count or sale the stock rules refuse (ADR 0073).
        $exceptions->map(fn (StockRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A measurement or goal the progress rules refuse (ADR 0074).
        $exceptions->map(fn (ProgressRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A class booking or change the timetable's rules refuse (ADR 0055).
        $exceptions->map(fn (ClassRefused $exception) => ValidationException::withMessages([
            $exception->field => $exception->getMessage(),
        ]));

        // A gym the platform paused: forbidden, with a code the apps can show a screen for (ADR 0043).
        $exceptions->dontReport(GymSuspended::class);
        $exceptions->render(function (GymSuspended $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $exception->getMessage(), 'code' => $exception->apiCode], 403);
            }
        });

        // Something the gym's platform plan doesn't include or allows no more of (ADR 0081),
        // refused by the plan itself or before a policy was asked.
        $exceptions->dontReport(NotInPackage::class);
        $exceptions->render(function (NotInPackage $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $exception->getMessage(), 'code' => $exception->apiCode], 403);
            }
        });
        $exceptions->render(function (AccessDeniedHttpException $exception, Request $request) {
            $denied = $exception->getPrevious();
            $code = $denied instanceof AuthorizationException ? $denied->getCode() : null;

            if ($request->is('api/*') && in_array($code, [NotInPackage::CODE, NotInPackage::CODE_LIMIT], true)) {
                return response()->json(['message' => $exception->getMessage(), 'code' => $code], 403);
            }
        });

        // Offline scanning without a signing key: not available, with how to set it up (ADR 0038).
        $exceptions->render(function (DoorListNotSetUp $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $exception->getMessage()], 503);
            }
        });

        // Chapa refused a request or didn't answer: a bad gateway, with Chapa's reason.
        $exceptions->render(function (ChapaRequestFailed $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $exception->getMessage()], 502);
            }
        });

        // Unhandled errors go to Sentry when SENTRY_LARAVEL_DSN is set (ADR 0028), with
        // only the user's id and the gym's slug: no names, phone numbers or request bodies.
        // Validation errors, 404s and the refusals above are expected answers, so Laravel
        // doesn't report them.
        $exceptions->reportable(function (Throwable $exception): void {
            $currentOrganization = app(CurrentOrganization::class);
            $userId = auth()->id();

            configureScope(function (Scope $scope) use ($currentOrganization, $userId): void {
                $scope->setUser($userId === null ? [] : ['id' => (string) $userId]);
                $scope->setTag('gym', $currentOrganization->has() ? $currentOrganization->get()->slug : 'none');
            });
        });
        Integration::handles($exceptions);
    })->create();
