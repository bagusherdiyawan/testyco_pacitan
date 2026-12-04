<?php

namespace App\Modules\Commercial;

use App\Modules\Identity\Presentation\ApiSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class CommercialServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', ApiSession::class])->group(function () {
            Route::get('/app/organizations/{organization}/commercial-agreements', fn (string $organization) => redirect('/governance?organization='.urlencode($organization).'&tab=commercial'));
            Route::get('/app/organizations/{organization}/commercial-agreements/{agreement}', fn (string $organization) => redirect('/governance?organization='.urlencode($organization).'&tab=commercial'));
        });
    }
}
