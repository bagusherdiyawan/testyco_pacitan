<?php

namespace App\Modules\Reliability;

use App\Modules\Identity\Presentation\ApiSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class ReliabilityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', ApiSession::class])->group(function () {
            Route::get('/app/inbox', fn () => redirect('/inbox'));
            Route::get('/app/stores/{store}/food-safety/fefo', fn (string $store) => redirect('/batch-expiry?store='.urlencode($store)));
            Route::get('/app/organizations/{organization}/food-safety', fn (string $organization) => redirect('/governance?organization='.urlencode($organization).'&tab=food_safety'));
            Route::get('/app/organizations/{organization}/recalls', fn (string $organization) => redirect('/governance?organization='.urlencode($organization).'&tab=recalls'));
            Route::get('/app/organizations/{organization}/recalls/{campaign}', fn (string $organization) => redirect('/governance?organization='.urlencode($organization).'&tab=recalls'));
        });
    }
}
