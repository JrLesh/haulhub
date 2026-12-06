<?php
use App\Http\Controllers\Api\V1\CommandController as C;
use App\Http\Middleware\{AssignRequestId,RequireHaulHubSession};
use Illuminate\Support\Facades\Route;
Route::prefix('v1/admin/command/{platform}')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-command'])->group(function(){
    Route::get('/overview',[C::class,'overview']);
    Route::get('/directory/{kind}',[C::class,'directory'])->whereIn('kind',['users','organisations']);
    Route::get('/audit',[C::class,'audit']);
    Route::post('/users/{user}/status',[C::class,'account'])->middleware('throttle:20,1,hh-command-write');
    Route::get('/cases/{kind}',[C::class,'cases'])->whereIn('kind',['incident','dispute']);
    Route::get('/cases/{kind}/{case}',[C::class,'detail'])->whereIn('kind',['incident','dispute']);
    Route::post('/cases/{kind}/{case}/{action}',[C::class,'manage'])->whereIn('kind',['incident','dispute'])->whereIn('action',['assign','escalate','resolve'])->middleware('throttle:20,1,hh-command-write');
});
Route::prefix('v1/organisations/{organisation}/shipments/{shipment}/finance-disputes')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-finance-dispute'])->group(function(){
    Route::get('/',[C::class,'participantCases']);
    Route::post('/',[C::class,'financeDispute'])->middleware('throttle:10,1,hh-dispute-write');
});
