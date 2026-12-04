<?php

namespace App\Modules\Consumables;

use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Identity\Presentation\ApiSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class ConsumablesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->getProvider(IdentityServiceProvider::class)) {
            throw new \LogicException('Consumables web requires Identity.');
        }
        Route::middleware(['web', ApiSession::class])->group(function () {
            Route::get('/app/stores/{store}/consumables', fn (string $store) => redirect('/consumables?store='.urlencode($store)));
            Route::get('/app/organizations/{organization}/consumables', fn () => redirect('/consumables'));
        });
    }
}
