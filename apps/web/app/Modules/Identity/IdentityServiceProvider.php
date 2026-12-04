<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Presentation\ApiSession;
use App\Modules\Identity\Presentation\AuditExportController;
use App\Modules\Identity\Presentation\AuthController;
use App\Modules\Identity\Presentation\SecurityController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class IdentityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('web')->group(function () {
            $security = SecurityController::class;
            Route::get('/login/mfa', [$security, 'mfaForm']);
            Route::post('/login/mfa', [$security, 'mfa'])->middleware('throttle:5,1');
            Route::get('/forgot-password', [$security, 'forgotForm']);
            Route::post('/forgot-password', [$security, 'forgot'])->middleware('throttle:5,1');
            Route::get('/reset-password', [$security, 'resetForm']);
            Route::post('/reset-password', [$security, 'reset'])->middleware('throttle:5,1');
            Route::get('/login', [AuthController::class, 'form'])->name('login');
            Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

            Route::middleware(ApiSession::class)->group(function () {
                Route::post('/logout', [AuthController::class, 'logout']);

                // Essential private CSV export proxy
                Route::get('/app/organizations/{organization}/audit/export', AuditExportController::class);

                // Clean redirects from legacy /app and /filament paths to root workspace URLs
                Route::get('/filament', fn () => redirect('/dashboard'));
                Route::get('/filament/{path}', function (Request $r, string $path) {
                    $qs = $r->getQueryString();

                    return redirect('/'.ltrim($path, '/').($qs ? '?'.$qs : ''));
                })->where('path', '.*');
                Route::get('/app', fn () => redirect('/dashboard'));
                Route::get('/app/account', fn () => redirect('/account'));
                Route::get('/app/account/security', fn () => redirect('/account'));
                Route::get('/app/organizations/{organization}', fn (string $organization) => redirect('/team?organization='.urlencode($organization)));
                Route::get('/app/organizations/{organization}/audit', fn (string $organization) => redirect('/audit?organization='.urlencode($organization)));
            });
        });
    }
}
