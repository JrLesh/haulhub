<?php
use App\Http\Controllers\Api\V1\ShipmentController as C;
use App\Http\Middleware\{AssignRequestId,RequireHaulHubSession};
use Illuminate\Support\Facades\Route;
Route::prefix('v1/organisations/{organisation}/shipments/{shipment}')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-shipment'])->group(function(){
    Route::get('/',[C::class,'show']);
    Route::post('/events',[C::class,'progress']);
    Route::post('/pod',[C::class,'upload'])->middleware('throttle:10,1,hh-pod-upload');
    Route::get('/pod/{pod}/download',[C::class,'download']);
    Route::post('/pod/{pod}/decision',[C::class,'decision']);
    Route::post('/incidents',[C::class,'incident']);
});
Route::prefix('v1/admin/organisations/{organisation}/shipments/{shipment}')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-shipment-admin'])->group(function(){
    Route::get('/',[C::class,'adminShow']);
    Route::get('/pod/{pod}/download',[C::class,'adminDownload']);
    Route::post('/pod/{pod}/scan',[C::class,'scan']);
    Route::post('/cases/{kind}/{case}/resolve',[C::class,'resolve'])->whereIn('kind',['incident','dispute']);
    Route::post('/close',[C::class,'close']);
});
