<?php
use App\Http\Controllers\Api\V1\NotificationController as C;
use App\Http\Middleware\{AssignRequestId,RequireHaulHubSession};
use Illuminate\Support\Facades\Route;
Route::prefix('v1/notifications')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-inbox'])->group(function(){
    Route::get('/',[C::class,'inbox']);
    Route::get('/preferences',[C::class,'preferences']);
    Route::patch('/preferences',[C::class,'setPreferences']);
    Route::post('/read-all',[C::class,'readAll']);
    Route::patch('/{notification}',[C::class,'read'])->whereUuid('notification');
});
Route::prefix('v1/organisations/{organisation}/shipments/{shipment}/messages')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-messages'])->group(function(){
    Route::get('/',[C::class,'messages']);
    Route::post('/',[C::class,'send'])->middleware('throttle:20,1,hh-message-send');
    Route::post('/{message}/report',[C::class,'report'])->middleware('throttle:10,1,hh-message-report');
});
Route::prefix('v1/admin/command/{platform}/communications')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-communication-admin'])->group(function(){
    Route::get('/health',[C::class,'health']);
    Route::get('/reports',[C::class,'reports']);
});
