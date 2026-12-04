<?php

namespace App\Modules\RetailFrozen;

use App\Modules\Identity\Presentation\ActiveUser;
use App\Modules\Inventory\InventoryServiceProvider;
use App\Modules\RetailFrozen\Presentation\RetailFrozenController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class RetailFrozenServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! app()->getProvider(InventoryServiceProvider::class)) {
            throw new \LogicException('RetailFrozen requires Inventory.');
        }

        Route::prefix('api/v1/organizations/{organization}/retail-frozen')
            ->middleware(['api', 'auth:sanctum', ActiveUser::class, 'throttle:business'])
            ->group(function () {
                Route::get('context', [RetailFrozenController::class, 'context']);
                Route::post('customers', [RetailFrozenController::class, 'saveCustomer']);
                Route::post('volume-tiers', [RetailFrozenController::class, 'saveVolumeTier']);
                Route::post('transactions', [RetailFrozenController::class, 'createTransaction']);
                Route::post('transactions/{transaction}/reconcile', [RetailFrozenController::class, 'reconcile']);
                Route::post('transactions/{transaction}/payments', [RetailFrozenController::class, 'recordPayment']);
            });
    }
}
