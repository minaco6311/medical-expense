<?php

namespace App\Services\Auth;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Google OAuth 2.0 / OpenID Connect（認可コード + PKCE）。
 *
 * - state は 1 回限り（セッションから pull）、有効期限付き、hash_equals で比較。
 * - email_verified は真偽値 true のみ受け付ける。
 * - 許可リストが空、または資格情報が未設定なら拒否する。
 * - トークン・応答本文・メールアドレスはログに出さない。
 */
final class GoogleOAuth
{
    private const SESSION_KEY = 'auth.google.pending';

    public function isConfigured(): bool
    {
        return filled($this->config('client_id'))
            && filled($this->config('client_secret'))
            && filled($this->config('redirect'))
            && $this->allowedEmails() !== [];
    }

    /** @return list<string> */
    public function allowedEmails(): array
    {
        $emails = $this->config('allowed_emails', []);

        if (is_string($emails)) {
            $emails = explode(',', $emails);
        }

        if (! is_array($emails)) {
            return [];
        }

        $normalized = array_map(static fn (mixed $email): string => Str::lower(trim((string) $email)), $emails);

        return array_values(array_unique(array_filter($normalized, static fn (string $email): bool => $email !== '')));
    }

    /** state と PKCE verifier をセッションに保存し、Google の認可 URL を返す。 */
    public function authorizationUrl(Session $session): string
    {
        $this->ensureConfigured();

        $state = Str::random(64);
        $verifier = Str::random(128);

        $session->put(self::SESSION_KEY, [
            'state' => $state,
            'verifier' => $verifier,
            'expires_at' => now()->addSeconds((int) $this->config('state_ttl', 600))->getTimestamp(),
        ]);

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->config('client_id'),
            'redirect_uri' => $this->config('redirect'),
            'scope' => 'openid email profile',
            'state' => $state,
            'code_challenge' => self::codeChallenge($verifier),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);

        return $this->config('authorize_url').'?'.$query;
    }

    /** コールバックを検証し、Google アカウント情報を返す。失敗時は GoogleAuthException。 */
    public function resolveIdentity(Request $request): GoogleIdentity
    {
        // 成否にかかわらず state はここで消費する（再利用不可）。
        $pending = $request->session()->pull(self::SESSION_KEY);

        $this->ensureConfigured();
        $verifier = $this->verifyState($pending, $request->query('state'));

        if ($request->query('error') !== null) {
            throw GoogleAuthException::cancelled();
        }

        $code = $request->query('code');

        if (! is_string($code) || $code === '') {
            throw GoogleAuthException::invalidProfile();
        }

        return $this->identityFrom($this->fetchProfile($this->exchangeCode($code, $verifier)));
    }

    public static function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function verifyState(mixed $pending, mixed $given): string
    {
        if (! is_array($pending)
            || ! is_string($pending['state'] ?? null)
            || ! is_string($pending['verifier'] ?? null)
            || ! is_int($pending['expires_at'] ?? null)
            || ! is_string($given)
            || ! hash_equals($pending['state'], $given)
            || now()->getTimestamp() > $pending['expires_at']
        ) {
            throw GoogleAuthException::invalidState();
        }

        return $pending['verifier'];
    }

    private function exchangeCode(string $code, string $verifier): string
    {
        try {
            $response = $this->http()->asForm()->post($this->config('token_url'), [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $this->config('redirect'),
                'client_id' => $this->config('client_id'),
                'client_secret' => $this->config('client_secret'),
                'code_verifier' => $verifier,
            ]);
        } catch (ConnectionException) {
            throw $this->upstreamFailure('token', null);
        }

        $token = $response->successful() ? $response->json('access_token') : null;

        if (! is_string($token) || $token === '') {
            throw $this->upstreamFailure('token', $response->status());
        }

        return $token;
    }

    /** @return array<string, mixed> */
    private function fetchProfile(string $accessToken): array
    {
        try {
            $response = $this->http()->withToken($accessToken)->get($this->config('userinfo_url'));
        } catch (ConnectionException) {
            throw $this->upstreamFailure('userinfo', null);
        }

        $profile = $response->successful() ? $response->json() : null;

        if (! is_array($profile)) {
            throw $this->upstreamFailure('userinfo', $response->status());
        }

        return $profile;
    }

    /** @param array<string, mixed> $profile */
    private function identityFrom(array $profile): GoogleIdentity
    {
        $subject = $profile['sub'] ?? null;
        $email = $profile['email'] ?? null;

        if (! is_string($subject) || preg_match('/\A[0-9A-Za-z_-]{1,255}\z/', $subject) !== 1
            || ! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false
        ) {
            throw GoogleAuthException::invalidProfile();
        }

        // 文字列 "true" 等は受け付けない。
        if (($profile['email_verified'] ?? null) !== true) {
            throw GoogleAuthException::unverifiedEmail();
        }

        $email = Str::lower($email);

        if (! in_array($email, $this->allowedEmails(), true)) {
            throw GoogleAuthException::notAllowed();
        }

        $name = is_string($profile['name'] ?? null) ? trim($profile['name']) : '';

        return new GoogleIdentity(
            subject: $subject,
            email: $email,
            name: Str::substr($name !== '' ? $name : Str::before($email, '@'), 0, 255),
        );
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->connectTimeout(5)
            ->timeout((int) $this->config('timeout', 10));
    }

    private function upstreamFailure(string $step, ?int $status): GoogleAuthException
    {
        Log::warning('Google OAuth request failed.', ['step' => $step, 'status' => $status]);

        return GoogleAuthException::upstream();
    }

    private function ensureConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw GoogleAuthException::notConfigured();
        }
    }

    private function config(string $key, mixed $default = null): mixed
    {
        return config('services.google.'.$key, $default);
    }
}
