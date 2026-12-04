<?php

namespace App\Http\Controllers\Auth;

use App\Services\Auth\GoogleAuthException;
use App\Services\Auth\GoogleOAuth;
use App\Services\Auth\GoogleUserResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

final class GoogleLoginController
{
    public function __construct(private readonly GoogleOAuth $google)
    {
    }

    public function redirect(Request $request): RedirectResponse
    {
        try {
            return redirect()->away($this->google->authorizationUrl($request->session()));
        } catch (GoogleAuthException $e) {
            return $this->fail($e);
        }
    }

    public function callback(Request $request, GoogleUserResolver $resolver): RedirectResponse
    {
        try {
            $user = $resolver->resolve($this->google->resolveIdentity($request));
        } catch (GoogleAuthException $e) {
            return $this->fail($e);
        }

        Auth::login($user);
        $request->session()->regenerate(true);

        return redirect()->intended(route('home'));
    }

    private function fail(GoogleAuthException $e): RedirectResponse
    {
        // 理由コードのみ記録する（メールアドレス・応答本文・トークンは記録しない）。
        Log::notice('Google login rejected.', ['reason' => $e->reason]);

        return redirect()->route('login')->withErrors(['auth' => $e->getMessage()]);
    }
}
