<?php

namespace App\Modules\Operations;

use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Identity\Presentation\ApiSession;
use App\Modules\Operations\Presentation\LedgerExportController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class OperationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->getProvider(IdentityServiceProvider::class)) {
            throw new \LogicException('Operations requires Identity.');
        }
        Route::middleware(['web', ApiSession::class])->group(function () {
            // Essential private CSV export proxy
            Route::get('/app/stores/{store}/inventory/ledger/export', LedgerExportController::class);

            // Clean redirects from legacy /app UI paths to Filament
            Route::get('/app/stores/{store}/operations', fn (string $store) => redirect('/store-operations?store='.urlencode($store)));
            Route::get('/app/stores/{store}/stock-control', fn (string $store) => redirect('/stock-control?store='.urlencode($store)));
            Route::get('/app/stores/{store}/inventory/ledger', function (Request $r, string $store) {
                $q = array_filter(['store' => $store, 'batch_id' => $r->query('batch_id')]);

                return redirect('/stock-ledger?'.http_build_query($q));
            });
            Route::get('/app/stores/{store}/inventory/batch-expiry', fn (string $store) => redirect('/batch-expiry?store='.urlencode($store)));
            Route::get('/app/stores/{store}/stock-minimums', fn (string $store) => redirect('/stock-minimums?store='.urlencode($store)));
            Route::get('/app/supply/orders', fn () => redirect('/orders'));
            Route::get('/app/orders/{order}', fn (string $order) => redirect('/order-detail?order='.urlencode($order)));
        });
    }
}
