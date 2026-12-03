<?php
use App\Http\Controllers\Api\V1\QuotationController as C;
use App\Http\Middleware\{AssignRequestId,RequireHaulHubSession};
use Illuminate\Support\Facades\Route;
Route::prefix('v1/organisations/{organisation}/loads/{load}/quotations')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-quotation'])->group(function () {
    Route::get('/',[C::class,'index']);
    Route::post('/',[C::class,'create'])->middleware('throttle:20,1,hh-quotation-write');
    Route::get('/{bid}',[C::class,'history']);
    Route::post('/{bid}/revisions',[C::class,'revise'])->middleware('throttle:20,1,hh-quotation-write');
    Route::post('/{bid}/reject',[C::class,'reject'])->middleware('throttle:20,1,hh-quotation-write');
    Route::post('/{bid}/withdraw',[C::class,'withdraw'])->middleware('throttle:20,1,hh-quotation-write');
});
