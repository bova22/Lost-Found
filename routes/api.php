<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\ItemController;
use App\Http\Controllers\Api\MatchController;
use App\Http\Controllers\Api\ModerationController;
use App\Http\Controllers\Api\PhotoController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ReferenceDataController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ResponseController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

Route::middleware('auth.optional')->group(function () {
    Route::get('reference-data', [ReferenceDataController::class, 'index']);
    Route::get('items', [ItemController::class, 'index']);
    Route::get('items/{item}', [ItemController::class, 'show'])->whereNumber('item');
    Route::get('photos/{photo}', [PhotoController::class, 'show'])->whereNumber('photo');
});

Route::prefix('auth')->group(function () {
    Route::middleware('web')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:registration');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:auth');
    });
    // Bearer credentials endpoint is explicitly stateless even with an Origin.
    Route::post('token', [AuthController::class, 'token'])->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)->middleware('throttle:auth');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:password-reset');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:password-reset');
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('logout-all', [AuthController::class, 'logoutAll']);
    });
});

Route::middleware('auth:sanctum')->group(function () {
    Route::patch('me/profile', [ProfileController::class, 'update']);
    Route::patch('me/password', [ProfileController::class, 'updatePassword']);
    Route::get('me/items', [ItemController::class, 'mine']);
    Route::get('me/responses', [ResponseController::class, 'index']);
    Route::get('me/favorites', [FavoriteController::class, 'index']);
    Route::post('items', [ItemController::class, 'store']);
    Route::patch('items/{item}', [ItemController::class, 'update']);
    Route::delete('items/{item}', [ItemController::class, 'destroy']);
    Route::post('items/{item}/close', [ItemController::class, 'close']);
    Route::get('items/{item}/contact', [ItemController::class, 'contact'])->middleware('throttle:contact');
    Route::get('items/{item}/matches', [MatchController::class, 'index']);
    Route::delete('items/{item}/matches/{match}', [MatchController::class, 'destroy']);
    Route::post('items/{item}/responses', [ResponseController::class, 'store'])->middleware('throttle:responses');
    Route::patch('responses/{response}', [ResponseController::class, 'update']);
    Route::post('items/{item}/favorite', [FavoriteController::class, 'store']);
    Route::delete('items/{item}/favorite', [FavoriteController::class, 'destroy'])->withTrashed();
    Route::post('items/{item}/reports', [ReportController::class, 'store'])->middleware('throttle:reports');
});

Route::prefix('moderation')->middleware(['auth:sanctum', 'role:moderator'])->group(function () {
    Route::get('reports', [ModerationController::class, 'index']);
    Route::patch('reports/{report}', [ModerationController::class, 'update']);
    Route::post('items/{item}/restore', [ModerationController::class, 'restore']);
    Route::get('logs', [ModerationController::class, 'logs']);
    Route::get('metrics', [ModerationController::class, 'metrics']);
});
