<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Pages\Tenancy\EditCompanyProfile;
use App\Filament\Pages\Tenancy\RegisterCompany;
use App\Http\Middleware\EnsureRoleHasMfa;
use App\Http\Middleware\SetCompanyContextFromTenant;
use App\Models\Company;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Forms\Components\DatePicker;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Infolists\Components\IconEntry;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Tables\Columns\IconColumn;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        // A "no" (not a withholding agent, not VAT-exempt) is a fact, not an
        // error: show false booleans in gray rather than red.
        IconColumn::configureUsing(fn (IconColumn $column): IconColumn => $column->falseColor('gray'));
        IconEntry::configureUsing(fn (IconEntry $entry): IconEntry => $entry->falseColor('gray'));

        // Filament's calendar pop-up instead of the browser's date box: dates
        // read "Sep 30, 2026" and the picker looks the same in every browser.
        DatePicker::configureUsing(fn (DatePicker $picker): DatePicker => $picker->native(false)->closeOnDateSelection());
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->login()
            // Each user may turn on an authenticator app (with recovery codes) from their
            // profile; Company settings can make it mandatory for chosen roles, which the
            // role-aware middleware enforces instead of Filament's all-or-nothing one.
            ->profile()
            ->multiFactorAuthentication([
                AppAuthentication::make()->recoverable()->regenerableRecoveryCodes(),
            ], isRequired: true)
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureRoleHasMfa::class)
            // Every resource model must have a policy (app/Policies); a missing
            // one throws instead of silently allowing every company member.
            ->strictAuthorization()
            ->tenant(Company::class)
            ->tenantRegistration(RegisterCompany::class)
            ->tenantProfile(EditCompanyProfile::class)
            ->tenantMiddleware([
                SetCompanyContextFromTenant::class,
            ], isPersistent: true)
            ->brandName('Apex Accounting')
            // The bell: import results, approval requests and the like.
            ->databaseNotifications()
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            // Includes the accounting Dashboard (App\Filament\Pages\Dashboard).
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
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
