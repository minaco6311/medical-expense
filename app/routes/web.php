<?php

use App\Http\Controllers\Auth\DemoLoginController;
use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use Illuminate\Support\Facades\Route;

Route::get('/up', fn () => response()->json(['status' => 'ok']));

Route::middleware('guest')->group(function (): void {
    Route::get('/login', LoginController::class)->name('login');

    Route::middleware('throttle:login')->group(function (): void {
        Route::post('/auth/google', [GoogleLoginController::class, 'redirect'])->name('auth.google.redirect');
        Route::get('/auth/google/callback', [GoogleLoginController::class, 'callback'])->name('auth.google.callback');
        Route::post('/demo/login', DemoLoginController::class)->name('demo.login');
    });
});

Route::middleware('auth')->group(function (): void {
    // ログイン後のホーム（業務画面は次工程で追加）。
    Route::view('/', 'home')->name('home');
    Route::post('/logout', LogoutController::class)->name('logout');
});
