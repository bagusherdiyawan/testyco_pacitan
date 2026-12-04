<?php

namespace App\Modules\Partnership;

use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Identity\Presentation\ApiSession;
use App\Modules\Partnership\Presentation\ContractController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class PartnershipServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->getProvider(IdentityServiceProvider::class)) {
            throw new \LogicException('Partnership requires Identity.');
        }
        Route::middleware(['web', ApiSession::class])->group(function () {
            // Essential private PDF attachment proxy
            Route::get('/app/organizations/{organization}/contracts/{contract}/attachment', [ContractController::class, 'attachment']);

            // Clean redirect from legacy /app contracts UI path to Filament
            Route::get('/app/organizations/{organization}/contracts', fn (string $organization) => redirect('/governance?organization='.urlencode($organization).'&tab=contracts'));
        });
    }
}
