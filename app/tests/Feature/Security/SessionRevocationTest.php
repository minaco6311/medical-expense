<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Services\Auth\DemoAccounts;
use App\Support\TrustedProxies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** ログイン済みセッションは、リクエストごとに現在の設定（デモ設定・Google 許可リスト）で再評価される。 */
class SessionRevocationTest extends TestCase
{
    use RefreshDatabase;

    private function demoLogin(string $key = 'a'): User
    {
        config(['auth.demo.enabled' => true]);
        $this->post(route('demo.login'), ['account' => $key])->assertRedirect(route('home'));

        return User::query()->where('email', DemoAccounts::ACCOUNTS[$key]['email'])->sole();
    }

    private function googleUser(string $email = 'google@example.test'): User
    {
        $user = new User(['name' => '合成 実アカウント']);
        $user->forceFill(['email' => $email, 'google_sub' => 'sub-'.md5($email), 'email_verified_at' => now()])->save();

        return $user;
    }

    public function test_demo_session_works_only_while_explicitly_enabled(): void
    {
        $this->demoLogin();
        $this->get(route('expenses.index'))->assertOk();
        $this->assertAuthenticated();
    }

    public function test_existing_demo_session_is_revoked_when_the_setting_is_removed(): void
    {
        $this->demoLogin();
        config(['auth.demo.enabled' => false]);

        $this->get(route('expenses.index'))
            ->assertRedirect(route('login'))
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertGuest();
        $this->get(route('expenses.index'))->assertRedirect(route('login'));
    }

    public function test_existing_demo_session_is_revoked_in_production_even_if_flag_remains(): void
    {
        $this->demoLogin();
        $this->app['env'] = 'production';

        $this->getJson(route('family-members.candidates'))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_revoked_demo_session_cannot_write_anything(): void
    {
        $user = $this->demoLogin('b');
        config(['auth.demo.enabled' => false]);

        $this->post(route('years.store'), ['year' => 2026])->assertRedirect(route('login'));
        $this->post(route('family-members.store'), ['name' => '合成名'])->assertRedirect(route('login'));

        $this->assertSame(0, $user->calendarYears()->count());
        $this->assertSame(0, $user->familyMembers()->count());
    }

    public function test_session_data_is_discarded_on_revocation(): void
    {
        $this->demoLogin();
        $this->withSession(['backup.restore' => ['token' => str_repeat('a', 32)]]);
        config(['auth.demo.enabled' => false]);

        $this->get(route('backup.index'))->assertRedirect(route('login'));

        $this->assertNull(session('backup.restore'));
    }

    public function test_google_session_is_valid_only_while_on_the_allowlist(): void
    {
        $user = $this->googleUser('Real@Example.com');
        config(['services.google.allowed_emails' => ['real@example.com']]);

        $this->actingAs($user)->get(route('expenses.index'))->assertOk();

        config(['services.google.allowed_emails' => ['someone-else@example.com']]);
        $this->get(route('expenses.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_google_session_is_revoked_when_the_allowlist_is_emptied(): void
    {
        $user = $this->googleUser();
        config(['services.google.allowed_emails' => []]);

        $this->actingAs($user)->post(route('years.store'), ['year' => 2026])->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame(0, $user->calendarYears()->count());
    }

    public function test_unverified_account_is_refused_even_on_the_allowlist(): void
    {
        $user = $this->googleUser();
        $user->forceFill(['email_verified_at' => null])->save();
        config(['services.google.allowed_emails' => [$user->email]]);

        $this->actingAs($user)->get(route('expenses.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_accounts_without_demo_email_or_google_subject_are_unaffected(): void
    {
        $user = User::create(['name' => '合成通常', 'email' => 'plain@example.test']);

        $this->actingAs($user)->get(route('expenses.index'))->assertOk();
    }

    public function test_a_google_user_cannot_pose_as_a_demo_account_to_bypass_the_allowlist(): void
    {
        $user = $this->googleUser('demo-a@example.test');
        config(['auth.demo.enabled' => true, 'services.google.allowed_emails' => []]);

        $this->actingAs($user)->get(route('expenses.index'))->assertRedirect(route('login'));
    }

    // ---- trusted proxy ----------------------------------------------------------------------------

    public function test_trusted_proxies_accept_only_explicit_addresses(): void
    {
        $this->assertSame([], TrustedProxies::parse(null));
        $this->assertSame([], TrustedProxies::parse(''));
        $this->assertSame([], TrustedProxies::parse('*'));
        $this->assertSame([], TrustedProxies::parse('**'));
        $this->assertSame([], TrustedProxies::parse('0.0.0.0/0, ::/0, not-an-ip, 10.0.0.1/33, 10.0.0.1/x'));
        $this->assertSame(
            ['10.0.0.1', '172.18.0.0/16', 'fd00::1', 'fd00::/8'],
            TrustedProxies::parse(' 10.0.0.1 ,*, 172.18.0.0/16,10.0.0.1, fd00::1, fd00::/8'),
        );
    }

    /** @return array{secure: bool, ip: string, host: string} */
    private function probe(string $remote): array
    {
        Route::middleware('web')->get('/_probe', fn (Request $request) => response()->json([
            'secure' => $request->isSecure(), 'ip' => $request->ip(), 'host' => $request->getHost(),
        ]));

        return $this->call('GET', 'http://localhost/_probe', [], [], [], [
            'REMOTE_ADDR' => $remote,
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
        ])->assertOk()->json();
    }

    public function test_forwarded_headers_are_ignored_without_a_trusted_proxy(): void
    {
        $seen = $this->probe('10.0.0.1');

        $this->assertFalse($seen['secure']);
        $this->assertSame('10.0.0.1', $seen['ip']);
        $this->assertNotSame('evil.example', $seen['host']);
    }

    public function test_https_is_accepted_only_from_an_explicitly_trusted_proxy(): void
    {
        config(['app.trusted_proxies' => '10.0.0.1']);
        $trusted = $this->probe('10.0.0.1');
        $this->assertTrue($trusted['secure']);
        $this->assertSame('203.0.113.9', $trusted['ip']);
        $this->assertNotSame('evil.example', $trusted['host']);

        $other = $this->probe('10.0.0.2');
        $this->assertFalse($other['secure']);
        $this->assertSame('10.0.0.2', $other['ip']);
    }
}
