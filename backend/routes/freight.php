<?php
use App\Http\Controllers\Api\V1\FreightController as C;
use App\Http\Middleware\{AssignRequestId,RequireHaulHubSession};
use Illuminate\Support\Facades\Route;

Route::prefix('v1/organisations/{organisation}')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-freight'])->group(function () {
    Route::get('/loads',[C::class,'index']);
    Route::post('/loads',[C::class,'create'])->middleware('throttle:20,1,hh-freight-write');
    Route::get('/loads/{load}',[C::class,'show']);
    Route::put('/loads/{load}',[C::class,'edit'])->middleware('throttle:20,1,hh-freight-write');
    Route::post('/loads/{load}/publish',[C::class,'publish'])->middleware('throttle:20,1,hh-freight-write');
    Route::post('/loads/{load}/cancel',[C::class,'cancel'])->middleware('throttle:20,1,hh-freight-write');
    Route::get('/marketplace/loads',[C::class,'market']);
    Route::get('/marketplace/loads/{load}',[C::class,'marketShow']);
});
