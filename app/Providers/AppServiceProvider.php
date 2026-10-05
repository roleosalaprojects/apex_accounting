<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\CompanyContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CompanyContext::class);
    }

    public function boot(): void
    {
        // Money is integers; guard against silent attribute typos in dev/CI.
        Model::shouldBeStrict(! $this->app->isProduction());
        Model::unguard(false);

        // Passport scopes per API client (§14).
        Passport::tokensCan([
            'je:post' => 'Post journal entries',
            'invoice:post' => 'Post invoices',
            'pos:post' => 'Send POS Z-readings to the inbox',
            'hrms:post' => 'Send HRMS payroll, expense claims and loans to the inbox',
            'reports:read' => 'Read reports and the chart of accounts',
        ]);

        // Login history + failed-attempt log (§13). The RecordLoginEvent listener
        // is auto-discovered for the Login/Failed/Logout events it type-hints.
    }
}
