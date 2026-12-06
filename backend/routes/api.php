
<?php

use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Middleware\AssignRequestId;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')
    ->middleware(AssignRequestId::class)
    ->group(function (): void {
        Route::get('/health', [HealthController::class, 'health'])
            ->name('health');

        Route::get('/ready', [HealthController::class, 'ready'])
            ->name('ready');
    });

require __DIR__.'/identity.php';
require __DIR__.'/organisations.php';
require __DIR__.'/freight.php';
require __DIR__.'/quotations.php';
require __DIR__.'/bookings.php';
require __DIR__.'/fleet.php';
require __DIR__.'/shipments.php';
require __DIR__.'/finance.php';
require __DIR__.'/command.php';
require __DIR__.'/notifications.php';