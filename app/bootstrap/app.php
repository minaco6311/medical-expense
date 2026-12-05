<?php

use App\Http\Middleware\PrivateWebResponse;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php')
    ->withCommands([\App\Console\Commands\PurgePendingReceipts::class])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(prepend: [PrivateWebResponse::class]);
        $middleware->trimStrings(except: ['backup_password', 'backup_password_confirmation']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', 'backup_password', 'backup_password_confirmation']);
        $exceptions->report(function (QueryException $error): void {
            $sqlState = (string) $error->getCode();
            Log::error('Database operation failed.', [
                'sqlstate' => preg_match('/\A[A-Z0-9]{5}\z/', $sqlState) ? $sqlState : null,
            ]);
        })->stop();
    })->create();
