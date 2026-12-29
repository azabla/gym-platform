<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Auth\EditProfile;
use App\Filament\Admin\Auth\Login;
use App\Filament\Admin\Support\ProblemsBar;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The admin panel at /admin, for the platform's own admins: open and pause
 * gyms and see how each is doing, across every gym. No tenant, its own
 * sign-in with an authenticator app's code, and in English. See ADR 0042
 * and ADR 0048.
 */
class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn (): HtmlString => new HtmlString(sprintf(
                    '<p class="fi-ta-text text-center text-sm mt-4"><a href="%s" class="fi-link fi-color-primary font-semibold underline">Forgot your password?</a></p>',
                    e(route('staff.password.forgot')),
                )),
            )
            // What is wrong with the system, for both kinds of admin (ADR 0084).
            ->renderHook(PanelsRenderHook::CONTENT_START, fn (): ?HtmlString => ProblemsBar::html())
            ->authGuard('admin_panel')
            // A code from an authenticator app as well as the password, set up on the first sign-in (ADR 0048).
            ->profile(EditProfile::class, isSimple: false)
            ->multiFactorAuthentication([
                AppAuthentication::make()
                    ->brandName('Gym Platform admin')
                    ->recoverable(),
            ], isRequired: true)
            // Slate and indigo, apart from the gyms' orange, so nobody mistakes one panel for the other.
            ->brandName('Gym Platform admin')
            ->favicon(asset('favicon.ico'))
            ->colors([
                'primary' => Color::Indigo,
                'gray' => Color::Slate,
                'success' => Color::Emerald,
                'warning' => Color::Amber,
                'danger' => Color::Rose,
                'info' => Color::Sky,
            ])
            ->font('Inter')
            ->darkMode()
            ->discoverResources(in: app_path('Filament/Admin/Resources'), for: 'App\Filament\Admin\Resources')
            ->discoverPages(in: app_path('Filament/Admin/Pages'), for: 'App\Filament\Admin\Pages')
            ->discoverWidgets(in: app_path('Filament/Admin/Widgets'), for: 'App\Filament\Admin\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
