<?php

namespace App\Http\Controllers\Auth;

use App\Services\Backup\BackupStaging;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class LogoutController
{
    public function __invoke(Request $request, BackupStaging $staging): RedirectResponse
    {
        $staging->discardPending($request->user(), $request->session());
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->with('session_ended', true)
            ->with('status', 'ログアウトしました。');
    }
}
