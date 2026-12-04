<?php

namespace App\Modules\Pos;

use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Identity\Presentation\ApiSession;
use App\Modules\Pos\Presentation\PosController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class PosServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->getProvider(IdentityServiceProvider::class)) {
            throw new \LogicException('POS web requires Identity.');
        }
        Route::middleware(['web', ApiSession::class])->group(function () {
            $c = PosController::class;
            // Essential thermal receipt print page, settings & private product image proxy
            Route::get('/app/stores/{store}/catalog/{product}/image', [$c, 'productImage']);
            Route::post('/app/pos/receipt-settings', [$c, 'saveReceiptSettings']);
            Route::get('/app/pos/sales/{sale}', [$c, 'receipt']);

            // Clean redirects from legacy /app POS UI paths to Filament
            Route::get('/app/stores/{store}/pos', fn (string $store) => redirect('/pos?store='.urlencode($store)));
            Route::get('/app/stores/{store}/pos/sales', fn (string $store) => redirect('/receipts?store='.urlencode($store)));
            Route::get('/app/stores/{store}/pos/report', fn () => redirect('/reports'));
            Route::get('/app/stores/{store}/pos/offline', fn (string $store) => redirect('/pos?store='.urlencode($store)));
        });
    }
}
