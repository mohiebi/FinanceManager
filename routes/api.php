<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\GoogleAuthController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\TelegramMiniAppController;
use App\Http\Middleware\TrackUserActivity;
use App\Http\Middleware\VerifyTelegramLaunch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(['throttle:60,1', VerifyTelegramLaunch::class])->group(function () {
    Route::get('telegram/app', [TelegramMiniAppController::class, 'data'])->name('telegram.app.data');
    Route::post('telegram/app', [TransactionController::class, 'store'])->name('telegram.app.store');
});

Route::prefix('auth')->name('api.auth.')->group(function () {
    Route::post('email/start', [AuthController::class, 'start'])->middleware('throttle:10,1')->name('email.start');
    Route::post('login/password', [AuthController::class, 'passwordLogin'])->middleware('throttle:login')->name('login.password');
    Route::post('login/google', [GoogleAuthController::class, 'login'])->middleware('throttle:login')->name('login.google');
    Route::post('recovery/send', [AuthController::class, 'sendRecovery'])->middleware('throttle:5,1')->name('recovery.send');
    Route::post('recovery/verify', [AuthController::class, 'verifyRecovery'])->middleware('throttle:10,1')->name('recovery.verify');
    Route::post('signup/verify', [AuthController::class, 'verifySignup'])->middleware('throttle:10,1')->name('signup.verify');
    Route::post('signup/complete', [AuthController::class, 'completeSignup'])->middleware('throttle:10,1')->name('signup.complete');

    Route::middleware(['auth:sanctum', TrackUserActivity::class])->group(function () {
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
    });
});

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware(['auth:sanctum', TrackUserActivity::class]);

Route::middleware(['auth:sanctum', TrackUserActivity::class])->name('api.')->group(function () {
    Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::apiResource('transactions', TransactionController::class);
    Route::apiResource('categories', CategoryController::class)->only(['index']);
});
