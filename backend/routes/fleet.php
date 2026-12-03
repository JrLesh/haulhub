<?php
use App\Http\Controllers\Api\V1\FleetController as C;
use App\Http\Middleware\{AssignRequestId,RequireHaulHubSession};
use Illuminate\Support\Facades\Route;
Route::prefix('v1/organisations/{organisation}')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-fleet'])->group(function(){
    Route::get('/fleet/{kind}',[C::class,'index'])->whereIn('kind',['vehicle','driver']);
    Route::post('/fleet/{kind}',[C::class,'create'])->whereIn('kind',['vehicle','driver']);
    Route::get('/fleet/{kind}/{asset}/credentials',[C::class,'evidence'])->whereIn('kind',['vehicle','driver']);
    Route::post('/fleet/{kind}/{asset}/credentials',[C::class,'submit'])->whereIn('kind',['vehicle','driver']);
    Route::post('/fleet/{kind}/{asset}/deactivate',[C::class,'deactivate'])->whereIn('kind',['vehicle','driver']);
    Route::get('/dispatch/shipments',[C::class,'dispatch']);
    Route::post('/dispatch/shipments/{shipment}/assign',[C::class,'assign']);
    Route::post('/dispatch/shipments/{shipment}/release',[C::class,'release']);
    Route::get('/driver/jobs',[C::class,'jobs']);
});
Route::prefix('v1/admin/organisations/{organisation}/fleet')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-fleet-admin'])->group(function(){
    Route::get('/{kind}/credentials',[C::class,'queue'])->whereIn('kind',['vehicle','driver']);
    Route::post('/{kind}/credentials/{credential}/review',[C::class,'review'])->whereIn('kind',['vehicle','driver']);
});
