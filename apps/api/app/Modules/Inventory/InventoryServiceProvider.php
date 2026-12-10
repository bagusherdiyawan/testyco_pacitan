<?php

namespace App\Modules\Inventory;

use App\Modules\Catalog\CatalogServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Identity\Presentation\ActiveUser;
use App\Modules\Inventory\Application\FoodSafety;
use App\Modules\Inventory\Presentation\InventoryController;
use App\Modules\Inventory\Presentation\LedgerExportController;
use App\Modules\Inventory\Presentation\PartnerStockOpeningController;
use App\Modules\Inventory\Presentation\StockControlController;
use App\Modules\Inventory\Presentation\StockMinimumController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class InventoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(FoodSafety::class);
    }

    public function boot(): void
    {
        if (! $this->app->getProvider(IdentityServiceProvider::class)) {
            throw new \LogicException('Inventory requires Identity.');
        }
        if (! $this->app->getProvider(CatalogServiceProvider::class)) {
            throw new \LogicException('Inventory requires Catalog.');
        }
        Route::prefix('api/v1')->middleware(['api', 'auth:sanctum', ActiveUser::class, 'throttle:business'])->group(function () {
            Route::get('stores/{store}/inventory/minimums', [StockMinimumController::class, 'index']);
            Route::get('stores/{store}/inventory/minimums/{product}', [StockMinimumController::class, 'show']);
            Route::post('stores/{store}/inventory/minimums/{product}', [StockMinimumController::class, 'configure']);
            $control = StockControlController::class;
            Route::get('stores/{store}/inventory/control-context', [$control, 'context']);
            Route::get('stores/{store}/inventory/processes', [$control, 'processes']);
            Route::post('stores/{store}/inventory/processes', [$control, 'process']);
            Route::get('stores/{store}/inventory/repack-products', [$control, 'repackProducts']);
            Route::post('stores/{store}/inventory/repack', [$control, 'repack']);
            Route::get('stores/{store}/inventory/releases', [$control, 'releasesList']);
            Route::post('stores/{store}/inventory/releases', [$control, 'releaseStock']);
            Route::get('stores/{store}/utilities', [$control, 'utilitiesList']);
            Route::post('stores/{store}/utilities', [$control, 'recordUtility']);
            Route::get('organizations/{organization}/inventory/transfers', [$control, 'transfersList']);
            Route::post('organizations/{organization}/inventory/transfers', [$control, 'sendTransfer']);
            Route::post('organizations/{organization}/inventory/transfers/{transfer}/receive', [$control, 'receiveTransfer']);
            Route::get('organizations/{organization}/inventory/expiring-soon', [$control, 'expiringSoon']);
            Route::get('stores/{store}/inventory/counts', [$control, 'counts']);
            Route::post('stores/{store}/inventory/counts', [$control, 'propose']);
            Route::post('inventory/counts/{count}/{action}', [$control, 'review'])->where('action', 'approve|reject|cancel');
            Route::get('stores/{store}/inventory/quarantine-releases', [$control, 'releases']);
            Route::post('stores/{store}/inventory/quarantine-releases', [$control, 'proposeRelease']);
            Route::post('inventory/quarantine-releases/{release}/{action}', [$control, 'reviewRelease'])->where('action', 'approve|reject|cancel');
            Route::get('stores/{store}/inventory/batches', [InventoryController::class, 'batches']);
            Route::get('stores/{store}/inventory/ledger/export', LedgerExportController::class);
            Route::get('stores/{store}/inventory/ledger', [InventoryController::class, 'ledger']);
            Route::get('stores/{store}/inventory/intake-products', [InventoryController::class, 'intakeProducts']);
            Route::post('stores/{store}/inventory/intakes/preview', [InventoryController::class, 'previewIntake']);
            Route::post('stores/{store}/inventory/intakes', [InventoryController::class, 'intake']);
            Route::get('partner-stock-openings', [PartnerStockOpeningController::class, 'index']);
            Route::post('stores/{store}/partner-stock-openings', [PartnerStockOpeningController::class, 'propose']);
            Route::post('partner-stock-openings/{opening}/{action}', [PartnerStockOpeningController::class, 'decide'])->where('action', 'approve|reject|cancel');
        });
    }
}
