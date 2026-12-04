<?php

namespace App\Modules\Catalog;

use App\Modules\Catalog\Presentation\CatalogExtensionController;
use App\Modules\Identity\Presentation\ApiSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class CatalogServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', ApiSession::class])->group(function () {
            // Essential private product image proxy
            Route::get('/app/organizations/{organization}/products/{product}/image', [CatalogExtensionController::class, 'image']);

            // Clean redirect from legacy /app catalog UI path to Filament
            Route::get('/app/organizations/{organization}/catalog', fn (string $organization) => redirect('/catalog?organization='.urlencode($organization)));
        });
    }
}
