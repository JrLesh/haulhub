<?php
use App\Http\Controllers\Api\V1\OrganisationController as C;
use App\Http\Middleware\{AssignRequestId,RequireHaulHubSession};
use Illuminate\Support\Facades\Route;
Route::prefix('v1')->middleware([AssignRequestId::class,'web',RequireHaulHubSession::class,'throttle:60,1,hh-org-global'])->group(function() {
    Route::post('/organisations',[C::class,'create'])->middleware('throttle:5,1,hh-org-mutation');
    Route::post('/invitations/{invitation}/accept',[C::class,'accept'])->middleware('throttle:10,1,hh-invite-accept');
    Route::prefix('organisations/{organisation}')->group(function() {
        Route::get('/',[C::class,'show']);
        Route::post('/invitations',[C::class,'invite'])->middleware('throttle:5,1,hh-org-mutation');
        Route::delete('/invitations/{invitation}',[C::class,'revokeInvitation']);
        Route::get('/members',[C::class,'members']);
        Route::delete('/members/{membership}',[C::class,'revokeMember']);
        Route::post('/documents',[C::class,'upload'])->middleware('throttle:5,1,hh-org-mutation');
        Route::post('/verifications',[C::class,'submit']);
    });
    Route::get('/admin/verifications',[C::class,'queue']);
    Route::prefix('admin/organisations/{organisation}')->group(function() {
        Route::get('/verifications/{verification}/documents',[C::class,'evidence']);
        Route::get('/documents/{document}/download',[C::class,'download']);
        Route::post('/verifications/{verification}/review',[C::class,'review']);
        Route::post('/suspend',[C::class,'suspend']);
    });
});
