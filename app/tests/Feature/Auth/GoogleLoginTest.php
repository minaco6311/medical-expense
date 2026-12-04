<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Auth\GoogleOAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\TestCase;

class GoogleLoginTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';

    private const CLIENT_SECRET = 'test-client-secret-value';

    /** @var array<string, mixed> Google userinfo の模擬応答（テスト中に差し替え可能） */
    private array $profile = [
        'sub' => '109876543210',
        'email' => 'allowed@example.com',
        'email_verified' => true,
        'name' => '合成 太郎',
    ];

    private int $tokenStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => self::CLIENT_SECRET,
            'services.google.redirect' => 'http://localhost/auth/google/callback',
            'services.google.allowed_emails' => ['allowed@example.com', 'Renamed@Example.com'],
        ]);

        Http::fake(fn (ClientRequest $request) => match ($request->url()) {
            self::TOKEN_URL => Http::response([
                'access_token' => 'fake-access-token',
                'token_type' => 'Bearer',
                'expires_in' => 3600,
            ], $this->tokenStatus),
            self::USERINFO_URL => Http::response($this->profile),
            default => null,
        });
    }

    public function test_redirect_contains_state_and_pkce(): void
    {
        $query = $this->startLogin();

        $this->assertSame('code', $query['response_type']);
        $this->assertSame('test-client-id', $query['client_id']);
        $this->assertSame('http://localhost/auth/google/callback', $query['redirect_uri']);
        $this->assertStringContainsString('openid', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $query['code_challenge']);
        $this->assertGreaterThanOrEqual(64, strlen($query['state']));
        Http::assertNothingSent();
    }

    public function test_successful_login_creates_user_identified_by_subject(): void
    {
        $query = $this->startLogin();

        $this->sendGoogleCallback($query)->assertRedirect(route('home'));

        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('109876543210', $user->google_sub);
        $this->assertSame('allowed@example.com', $user->email);
        $this->assertSame('合成 太郎', $user->name);
        $this->assertNotNull($user->email_verified_at);

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === self::TOKEN_URL
            && $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'test-auth-code'
            && $request['redirect_uri'] === 'http://localhost/auth/google/callback'
            && $request['client_secret'] === self::CLIENT_SECRET
            && GoogleOAuth::codeChallenge($request['code_verifier']) === $query['code_challenge']);

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === self::USERINFO_URL
            && $request->hasHeader('Authorization', 'Bearer fake-access-token'));
    }

    public function test_state_mismatch_is_rejected(): void
    {
        $query = $this->startLogin();

        $this->sendGoogleCallback(['state' => 'tampered'] + $query)
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('auth');

        $this->assertGuest();
        Http::assertNothingSent();

        // 不一致でも state は消費済みで、正しい値でも再利用できない。
        $this->sendGoogleCallback($query)->assertSessionHasErrors('auth');
        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_callback_without_pending_state_is_rejected(): void
    {
        $this->sendGoogleCallback(['state' => str_repeat('a', 64), 'code' => 'test-auth-code'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('auth');

        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_state_cannot_be_reused(): void
    {
        $query = $this->startLogin();

        $this->sendGoogleCallback($query)->assertRedirect(route('home'));
        $this->assertAuthenticated();

        auth()->logout();

        $this->sendGoogleCallback($query)
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('auth');

        $this->assertGuest();
        Http::assertSentCount(2); // 1 回目の token + userinfo のみ
    }

    public function test_expired_state_is_rejected(): void
    {
        $query = $this->startLogin();

        $this->travel(11)->minutes();

        $this->sendGoogleCallback($query)->assertSessionHasErrors('auth');
        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_google_error_response_is_shown_as_error(): void
    {
        $query = $this->startLogin();

        $this->get(route('auth.google.callback', ['state' => $query['state'], 'error' => 'access_denied']))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('auth');

        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_error_is_displayed_on_login_page(): void
    {
        $this->followingRedirects()
            ->get(route('auth.google.callback', ['state' => 'x', 'code' => 'y']))
            ->assertOk()
            ->assertSee('ログイン要求が無効か、有効期限が切れています。');
    }

    public function test_unverified_email_is_rejected_strictly(): void
    {
        foreach ([false, 'true', 1, null] as $verified) {
            $this->profile['email_verified'] = $verified;

            $this->sendGoogleCallback($this->startLogin())->assertSessionHasErrors('auth');
            $this->assertGuest();
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_email_outside_allowlist_is_rejected(): void
    {
        $this->profile['email'] = 'stranger@example.com';

        $this->sendGoogleCallback($this->startLogin())->assertSessionHasErrors([
            'auth' => 'このGoogleアカウントは利用を許可されていません。',
        ]);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_allowlist_is_case_insensitive(): void
    {
        $this->profile['email'] = 'ALLOWED@example.com';

        $this->sendGoogleCallback($this->startLogin())->assertRedirect(route('home'));
        $this->assertSame('allowed@example.com', User::sole()->email);
    }

    public function test_login_is_refused_when_not_configured(): void
    {
        foreach (['client_id', 'client_secret', 'redirect', 'allowed_emails'] as $key) {
            $original = config('services.google.'.$key);
            config(['services.google.'.$key => $key === 'allowed_emails' ? [] : null]);

            $this->post(route('auth.google.redirect'))
                ->assertRedirect(route('login'))
                ->assertSessionHasErrors('auth');

            config(['services.google.'.$key => $original]);
        }

        Http::assertNothingSent();
    }

    public function test_callback_is_refused_when_configuration_removed(): void
    {
        $query = $this->startLogin();
        config(['services.google.allowed_emails' => []]);

        $this->sendGoogleCallback($query)->assertSessionHasErrors('auth');
        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_same_subject_continues_as_same_user_after_email_change(): void
    {
        $this->sendGoogleCallback($this->startLogin())->assertRedirect(route('home'));
        $firstId = User::sole()->id;
        $this->post(route('logout'));

        $this->profile['email'] = 'renamed@example.com';
        $this->profile['name'] = '別名';

        $this->sendGoogleCallback($this->startLogin())->assertRedirect(route('home'));

        $user = User::sole();
        $this->assertSame($firstId, $user->id);
        $this->assertAuthenticatedAs($user);
        $this->assertSame('renamed@example.com', $user->email);
        $this->assertSame('合成 太郎', $user->name, '表示名は初回登録時のまま');
    }

    public function test_existing_email_with_different_subject_is_rejected(): void
    {
        User::create(['name' => '既存', 'email' => 'allowed@example.com']);

        $this->sendGoogleCallback($this->startLogin())->assertSessionHasErrors('auth');

        $this->assertGuest();
        $this->assertNull(User::sole()->google_sub);
    }

    public function test_token_failure_does_not_log_secrets_or_responses(): void
    {
        $handler = new TestHandler;
        Log::swap(new Logger('oauth-test', [$handler]));
        $this->tokenStatus = 400;

        $this->sendGoogleCallback($this->startLogin())->assertSessionHasErrors('auth');
        $this->assertGuest();

        $this->assertTrue($handler->hasWarningRecords());
        $this->assertTrue($handler->hasNoticeRecords());
        $logged = json_encode($handler->getRecords(), JSON_THROW_ON_ERROR);
        foreach (['test-auth-code', self::CLIENT_SECRET, 'fake-access-token', 'allowed@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
        }
    }

    public function test_login_endpoints_are_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->post(route('auth.google.redirect'))->assertRedirect();
        }

        $this->post(route('auth.google.redirect'))->assertTooManyRequests();
    }

    public function test_google_redirect_requires_post(): void
    {
        $this->get('/auth/google')->assertMethodNotAllowed();
    }

    /** @return array<string, string> */
    private function startLogin(): array
    {
        $location = (string) $this->post(route('auth.google.redirect'))->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    /** @param array<string, string> $query */
    private function sendGoogleCallback(array $query): TestResponse
    {
        return $this->get(route('auth.google.callback', [
            'state' => $query['state'] ?? '',
            'code' => $query['code'] ?? 'test-auth-code',
        ]));
    }
}
