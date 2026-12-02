<?php
use App\Http\Controllers\Api\V1\IdentityController;
use App\Http\Middleware\{AssignRequestId,RequireHaulHubSession,RequireHaulHubPermission};
use Illuminate\Support\Facades\Route;

// Loaded by routes/api.php; web group adds encrypted cookies, sessions and CSRF.
Route::prefix('v1')->name('api.v1.')->middleware([AssignRequestId::class,'web'])->group(function () {
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::get('/csrf',[IdentityController::class,'csrf'])->name('csrf');
        Route::middleware('throttle:haulhub-identity')->group(function () {
            Route::post('/register',[IdentityController::class,'register'])->name('register');
            Route::post('/login',[IdentityController::class,'login'])->name('login');
            Route::post('/email/resend',[IdentityController::class,'resend'])->name('email.resend');
            Route::post('/email/verify',[IdentityController::class,'verify'])->name('email.verify');
            Route::post('/password/reset-request',[IdentityController::class,'resetRequest'])->name('password.request');
            Route::post('/password/reset',[IdentityController::class,'reset'])->name('password.reset');
        });
        Route::get('/me',[IdentityController::class,'me'])->middleware(RequireHaulHubSession::class)->name('me');
        Route::post('/logout',[IdentityController::class,'logout'])->name('logout');
    });
    Route::get('/organisations/{organisation}/workspace-access',[IdentityController::class,'workspace'])
        ->middleware([RequireHaulHubSession::class,RequireHaulHubPermission::class.':workspace.access'])->name('workspace.access');
});
