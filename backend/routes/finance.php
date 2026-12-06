<?php
use App\Http\Controllers\Api\V1\FinanceController as C;
use App\Http\Middleware\{AssignRequestId,RequireHaulHubSession};
use Illuminate\Support\Facades\Route;
Route::prefix('v1/organisations/{organisation}/finance')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-finance'])->group(function(){
    Route::get('/invoices',[C::class,'index']);
    Route::get('/invoices/{invoice}',[C::class,'show']);
    Route::post('/delegations',[C::class,'delegate']);
    Route::post('/delegations/{delegation}/revoke',[C::class,'revoke']);
});
Route::prefix('v1/admin/finance/{platform}')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-finance-admin'])->group(function(){
    Route::get('/requests',[C::class,'queue']);
    Route::get('/report',[C::class,'report']);
    Route::get('/invoices/{invoice}',[C::class,'adminShow']);
    Route::post('/bookings/{booking}/issue',[C::class,'issue']);
    Route::post('/invoices/{invoice}/payments',[C::class,'payment']);
    Route::post('/invoices/{invoice}/reversals',[C::class,'reversal']);
    Route::post('/invoices/{invoice}/adjustments',[C::class,'adjustment']);
    Route::post('/requests/{proposal}/review',[C::class,'review']);
});
