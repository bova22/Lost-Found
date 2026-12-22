<?php

use App\Http\Controllers\BoardController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\MetroController;
use App\Http\Controllers\StatisticsController;
use Illuminate\Support\Facades\Route;

Route::get('/', [BoardController::class, 'index'])->name('home');
Route::get('/catalog', [BoardController::class, 'index'])->name('catalog');
Route::get('/items/{item}', [BoardController::class, 'show'])->whereNumber('item')->name('items.show');

Route::get('/metro', MetroController::class)->name('metro');
Route::get('/statistics/{group?}', StatisticsController::class)
    ->whereIn('group', ['categories', 'districts'])->name('statistics');
Route::view('/about', 'about')->name('about');
Route::view('/safety', 'safety')->name('safety');
Route::view('/feedback', 'feedback')->name('feedback');
Route::post('/feedback', [FeedbackController::class, 'store'])->middleware('throttle:5,1')->name('feedback.store');

Route::view('/login', 'auth', ['mode' => 'login'])->name('login');
Route::view('/register', 'auth', ['mode' => 'register'])->name('register');
Route::view('/forgot-password', 'auth', ['mode' => 'forgot'])->name('password.request');
Route::view('/reset-password/{token?}', 'auth', ['mode' => 'reset'])->name('password.reset');

Route::middleware('auth')->group(function () {
    Route::get('/account/start', [BoardController::class, 'accountStart'])
        ->name('account.start');
    Route::get('/create', [BoardController::class, 'create'])->name('items.create');
    Route::get('/responses/unread', [InboxController::class, 'unread'])->name('responses.unread');
    Route::get('/responses', InboxController::class)->name('responses');
    Route::get('/profile', [BoardController::class, 'profile'])->name('profile');
    Route::get('/favorites', [BoardController::class, 'favorites'])->name('favorites');
    Route::get('/matches/{item}/compare/{match}', [BoardController::class, 'compare'])
        ->whereNumber(['item', 'match'])->name('compare');
    Route::get('/matches/{item?}', [BoardController::class, 'matches'])->whereNumber('item')->name('matches');
    Route::get('/admin/feedback', [FeedbackController::class, 'inbox'])->middleware('role:admin')->name('feedback.inbox');
});
