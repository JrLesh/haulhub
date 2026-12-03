<?php
use App\Http\Controllers\Api\V1\BookingController as C;
use App\Http\Middleware\{AssignRequestId,RequireHaulHubSession};
use Illuminate\Support\Facades\Route;
Route::prefix('v1/organisations/{organisation}')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-booking'])->group(function () {
    Route::post('/loads/{load}/quotations/{bid}/accept',[C::class,'accept'])->middleware('throttle:20,1,hh-booking-write');
    Route::get('/bookings',[C::class,'index']);
    Route::get('/bookings/{booking}',[C::class,'show']);
    Route::post('/bookings/{booking}/cancel',[C::class,'cancel'])->middleware('throttle:20,1,hh-booking-write');
});
