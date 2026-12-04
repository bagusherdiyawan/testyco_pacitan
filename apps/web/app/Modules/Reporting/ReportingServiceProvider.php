<?php

namespace App\Modules\Reporting;

use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Identity\Presentation\ApiSession;
use App\Modules\Reporting\Presentation\CashReportController;
use App\Modules\Reporting\Presentation\CommercialReportController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class ReportingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->getProvider(IdentityServiceProvider::class)) {
            throw new \LogicException('Reporting requires Identity.');
        }
        Route::middleware(['web', ApiSession::class])->group(function () {
            // Essential private CSV export proxies
            Route::get('/app/organizations/{organization}/reports/commercial/export', [CommercialReportController::class, 'export']);
            Route::get('/app/organizations/{organization}/reports/cash-sales/export', [CashReportController::class, 'export']);

            // Clean redirects from legacy /app reporting UI paths to Filament
            Route::get('/app/organizations/{organization}/reports/cash-sales', fn (string $organization) => redirect('/reports?organization='.urlencode($organization)));
            Route::get('/app/organizations/{organization}/reports/commercial', fn (string $organization) => redirect('/reports?organization='.urlencode($organization).'&tab=commercial'));
        });
    }
}
