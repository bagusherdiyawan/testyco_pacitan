<?php

namespace App\Modules\Manufacturing;

use App\Modules\Identity\Presentation\ApiSession;
use App\Modules\Manufacturing\Presentation\ErpController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class ManufacturingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['web', ApiSession::class])->group(function () {
            Route::get('/app/organizations/{organization}/erp', function (Request $r, string $organization) {
                $section = (string) $r->query('section', 'materials');
                $isProduction = in_array($section, ErpController::PRODUCTION_SECTIONS, true);
                $target = $isProduction ? '/erp' : '/accounting';

                return redirect($target.'?'.http_build_query(array_filter([
                    'organization' => $organization,
                    'section' => $section,
                ])));
            });
        });
    }
}
