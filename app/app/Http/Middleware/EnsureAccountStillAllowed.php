<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\DemoAccounts;
use App\Services\Auth\GoogleOAuth;
use App\Services\Backup\BackupStaging;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * ログイン済みセッションを、リクエストごとに現在の設定で再評価する。
 *
 * - 合成（デモ）アカウント: local/testing かつ明示設定が有効なときだけ使える。設定解除・本番では既存セッションも失効。
 * - 実 Google アカウント（google_sub あり）: 現在の許可リストに無いメールアドレスなら失効。
 * 失効時はセッションを破棄し、理由（メールアドレス等）は応答にもログにも出さない。
 */
final class EnsureAccountStillAllowed
{
    public function __construct(private readonly GoogleOAuth $google) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && ! $this->allowed($user)) {
            app(BackupStaging::class)->discardPending($user, $request->session());
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            return redirect()->route('login')
                ->with('session_ended', true)
                ->withErrors(['auth' => 'このアカウントでは利用できません。もう一度ログインしてください。']);
        }

        return $next($request);
    }

    private function allowed(User $user): bool
    {
        if (filled($user->google_sub)) {
            return $user->hasVerifiedEmail()
                && in_array(Str::lower(trim((string) $user->email)), $this->google->allowedEmails(), true);
        }

        $isDemo = collect(DemoAccounts::ACCOUNTS)->contains(
            static fn (array $account): bool => Str::lower((string) $user->email) === $account['email'],
        );

        return $isDemo ? DemoAccounts::enabled() : app()->environment('testing');
    }
}
