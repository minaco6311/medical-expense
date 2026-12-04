<?php

use App\Http\Controllers\Auth\DemoLoginController;
use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Masters\FamilyMemberController;
use App\Http\Controllers\Masters\MedicalProviderController;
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

    // 家族・医療機関マスタ。{record} はコントローラで所有者に限定して取得する（他人の ID は 404）。
    foreach ([
        'family-members' => FamilyMemberController::class,
        'medical-providers' => MedicalProviderController::class,
    ] as $prefix => $controller) {
        Route::prefix($prefix)->name($prefix.'.')->controller($controller)->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('/candidates', 'candidates')->name('candidates');
            Route::get('/create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('/{record}/edit', 'edit')->whereNumber('record')->name('edit');
            Route::put('/{record}', 'update')->whereNumber('record')->name('update');
            Route::post('/{record}/archive', 'archive')->whereNumber('record')->name('archive');
            Route::post('/{record}/unarchive', 'unarchive')->whereNumber('record')->name('unarchive');
        });
    }
});
