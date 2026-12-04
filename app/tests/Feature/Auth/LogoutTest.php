<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LogoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_logout_invalidates_session(): void
    {
        $user = User::create(['name' => '合成ユーザー', 'email' => 'logout@example.test']);

        $this->actingAs($user)
            ->withSession(['marker' => 'value'])
            ->post(route('logout'))
            ->assertRedirect(route('login'))
            ->assertSessionMissing('marker')
            ->assertSessionHas('status', 'ログアウトしました。');

        $this->assertGuest();
        $this->get(route('home'))->assertRedirect(route('login'));
    }

    public function test_logout_regenerates_csrf_token(): void
    {
        $user = User::create(['name' => '合成ユーザー', 'email' => 'logout@example.test']);
        $this->actingAs($user)->withSession(['_token' => 'old-token']);

        $this->post(route('logout'));

        $this->assertNotSame('old-token', session()->token());
    }

    public function test_logout_requires_post(): void
    {
        $user = User::create(['name' => '合成ユーザー', 'email' => 'logout@example.test']);

        $this->actingAs($user)->get('/logout')->assertMethodNotAllowed();
        $this->assertAuthenticatedAs($user);
    }

    public function test_logout_requires_csrf_token_outside_unit_test_mode(): void
    {
        $user = User::create(['name' => '合成ユーザー', 'email' => 'logout@example.test']);
        // Laravel はテスト環境で CSRF 検証を省略するため、本番扱いにして検証する。
        $this->app['env'] = 'production';

        $this->actingAs($user)->post(route('logout'))->assertStatus(419);
        $this->assertAuthenticatedAs($user);
    }

    public function test_guest_cannot_logout(): void
    {
        $this->post(route('logout'))->assertRedirect(route('login'));
    }
}
