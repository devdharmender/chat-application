<?php

use App\Http\Controllers\ChatController;
use App\Http\Controllers\LoginController;
use Illuminate\Support\Facades\Route;

Route::get('/login', [LoginController::class, 'showLogin'])->name('login');
Route::post('/login', [LoginController::class, 'login'])->name('login.submit');
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

// Route::get('/', [LoginController::class, 'dashboard'])->middleware('auth')->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/', [ChatController::class, 'index'])->name('dashboard');
    Route::get('/chat/token', [ChatController::class, 'token']);
    Route::get('/chat/conversations', [ChatController::class, 'conversations']);
    Route::get('/chat/users', [ChatController::class, 'users']);
    Route::get('/chat/history/{user}', [ChatController::class, 'history']);
    Route::post('/chat/read/{user}', [ChatController::class, 'markRead']);
});
