<?php

use App\Http\Controllers\Auth\DemoLoginController;
use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Backup\BackupController;
use App\Http\Controllers\Compensations\CompensationController;
use App\Http\Controllers\Exports\MedicalTaxExportController;
use App\Http\Controllers\Expenses\CalendarYearController;
use App\Http\Controllers\Expenses\MedicalExpenseController;
use App\Http\Controllers\Expenses\ReceiptController;
use App\Http\Controllers\Expenses\ReceiptDraftController;
use App\Http\Controllers\Masters\FamilyMemberController;
use App\Http\Controllers\Masters\MedicalProviderController;
use App\Http\Controllers\PwaController;
use App\Http\Controllers\SummaryController;
use App\Http\Middleware\EnsureAccountStillAllowed;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/up', fn () => response()->json(['status' => 'ok']));

Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])->group(function (): void {
    Route::get('/manifest.webmanifest', [PwaController::class, 'manifest'])->name('pwa.manifest');
    Route::get('/service-worker.js', [PwaController::class, 'serviceWorker'])->name('pwa.worker');
    Route::get('/offline', [PwaController::class, 'offline'])->name('pwa.offline');
});

Route::middleware('guest')->group(function (): void {
    Route::get('/login', LoginController::class)->name('login');

    Route::middleware('throttle:login')->group(function (): void {
        Route::post('/auth/google', [GoogleLoginController::class, 'redirect'])->name('auth.google.redirect');
        Route::get('/auth/google/callback', [GoogleLoginController::class, 'callback'])->name('auth.google.callback');
        Route::post('/demo/login', DemoLoginController::class)->name('demo.login');
    });
});

Route::middleware(['auth', EnsureAccountStillAllowed::class])->group(function (): void {
    Route::get('/', [SummaryController::class, 'home'])->name('home');
    Route::get('/summary', [SummaryController::class, 'index'])->name('summary.index');
    Route::get('/summary/export', [MedicalTaxExportController::class, 'show'])->name('summary.export');
    Route::post('/summary/export', [MedicalTaxExportController::class, 'download'])
        ->middleware('throttle:private-files')->name('summary.export.download');
    Route::view('/new', 'new')->name('new');
    Route::view('/settings', 'settings')->name('settings');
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
    // 医療機関は記録で使われていなければ削除できる（使用中はアーカイブを案内する）。
    Route::delete('/medical-providers/{record}', [MedicalProviderController::class, 'destroy'])
        ->whereNumber('record')->name('medical-providers.destroy');

    // 医療費・交通費。{expense} はコントローラで所有者に限定して取得する（他人の ID は 404）。
    Route::prefix('expenses')->name('expenses.')->controller(MedicalExpenseController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/trash', 'trash')->name('trash');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{expense}', 'show')->whereNumber('expense')->name('show');
        Route::get('/{expense}/edit', 'edit')->whereNumber('expense')->name('edit');
        Route::put('/{expense}', 'update')->whereNumber('expense')->name('update');
        Route::delete('/{expense}', 'destroy')->whereNumber('expense')->name('destroy');
        Route::post('/{expense}/restore', 'restore')->whereNumber('expense')->name('restore');
        Route::delete('/{expense}/force', 'forceDestroy')->whereNumber('expense')->name('force-destroy');
    });

    // 領収書画像。外部 URL は発行せず、ログイン中の所有者にだけアプリ経由で返す。
    Route::prefix('expenses/{expense}/receipt')->name('expenses.receipt.')->controller(ReceiptController::class)
        ->where(['expense' => '[0-9]+'])->group(function (): void {
            Route::get('/', 'show')->name('show');
            Route::get('/preview', 'preview')->name('preview');
            Route::post('/', 'store')->name('store');
            Route::delete('/', 'destroy')->name('destroy');
        });

    // 領収書の撮影・一括取り込みと OCR 下書きの確認。{draft} は所有者に限定して取得する（他人の ID は 404）。
    Route::prefix('drafts')->name('drafts.')->controller(ReceiptDraftController::class)
        ->where(['draft' => '[0-9]+'])->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::post('/trash/confirm', 'confirmTrashSelection')->name('trash.confirm');
            Route::delete('/trash', 'trashSelection')->name('trash.destroy');
            Route::get('/{draft}', 'show')->name('show');
            Route::delete('/{draft}', 'destroy')->name('destroy');
            Route::post('/{draft}/run', 'run')->middleware('throttle:30,1')->name('run');
            Route::post('/{draft}/replace', 'replace')->name('replace');
            Route::post('/{draft}/retry', 'retry')->name('retry');
            Route::post('/{draft}/confirm', 'confirm')->name('confirm');
        });

    // 補填（給付）と配賦。{compensation} はコントローラで所有者に限定して取得する（他人の ID は 404）。
    Route::prefix('compensations')->name('compensations.')->controller(CompensationController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{compensation}/edit', 'edit')->whereNumber('compensation')->name('edit');
        Route::put('/{compensation}', 'update')->whereNumber('compensation')->name('update');
        Route::delete('/{compensation}', 'destroy')->whereNumber('compensation')->name('destroy');
        Route::get('/{compensation}/allocations', 'allocations')->whereNumber('compensation')->name('allocations.edit');
        Route::put('/{compensation}/allocations', 'allocate')->whereNumber('compensation')->name('allocations.update');
    });

    // 暗号化バックアップの作成と、同じアカウントへの復元（プレビュー → 確認）。
    Route::prefix('backup')->name('backup.')->controller(BackupController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/download', 'download')->middleware('throttle:private-files')->name('download');
        Route::post('/restore/preview', 'preview')->middleware('throttle:private-files')->block(140, 5)->name('preview');
        Route::post('/restore', 'restore')->middleware('throttle:private-files')->block(140, 5)->name('restore');
        Route::post('/restore/cancel', 'cancel')->block(140, 5)->name('cancel');
    });

    // 年度の登録と申告済みの設定（年単位の操作）。{year} は西暦。
    Route::prefix('years')->name('years.')->controller(CalendarYearController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('/{year}/file', 'file')->whereNumber('year')->name('file');
        Route::post('/{year}/reopen', 'reopen')->whereNumber('year')->name('reopen');
    });
});
