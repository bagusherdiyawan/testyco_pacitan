<?php

namespace App\Modules\Assets;

use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Identity\Presentation\ApiSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class AssetsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->getProvider(IdentityServiceProvider::class)) {
            throw new \LogicException('Assets requires Identity.');
        }
        Route::middleware(['web', ApiSession::class])->group(function () {
            Route::get('/app/organizations/{organization}/assets', fn (string $organization) => redirect('/governance?organization='.urlencode($organization).'&tab=assets'));
            Route::get('/app/assets/{asset}', fn () => redirect('/governance?tab=assets'));
        });
    }
}
