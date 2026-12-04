<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_login_uses_two_fixed_synthetic_accounts(): void
    {
        config(['auth.demo.enabled' => true]);

        $this->post(route('demo.login'), ['account' => 'a'])->assertRedirect(route('home'));
        $userA = User::query()->where('email', 'demo-a@example.test')->sole();
        $this->assertAuthenticatedAs($userA);
        $this->assertNull($userA->google_sub);

        $this->post(route('logout'));

        $this->post(route('demo.login'), ['account' => 'b'])->assertRedirect(route('home'));
        $userB = User::query()->where('email', 'demo-b@example.test')->sole();
        $this->assertAuthenticatedAs($userB);
        $this->assertNotSame($userA->id, $userB->id);

        $this->post(route('logout'));
        $this->post(route('demo.login'), ['account' => 'a']);
        $this->assertAuthenticatedAs($userA);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_demo_buttons_are_shown_only_when_enabled(): void
    {
        config(['auth.demo.enabled' => false]);
        $this->get(route('login'))->assertOk()->assertDontSee('デモログイン');

        config(['auth.demo.enabled' => true]);
        $this->get(route('login'))->assertOk()->assertSee('デモログイン')->assertSee('合成ユーザーA');
    }

    public function test_demo_login_is_rejected_without_explicit_flag(): void
    {
        config(['auth.demo.enabled' => false]);

        $this->post(route('demo.login'), ['account' => 'a'])->assertNotFound();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_demo_login_is_rejected_in_production_even_with_flag(): void
    {
        config(['auth.demo.enabled' => true]);
        $this->app['env'] = 'production';
        // testing 以外では CSRF 検証が有効になるため、正しいトークンを送る。
        $this->withSession(['_token' => 'csrf-token']);

        $this->post(route('demo.login'), ['account' => 'a', '_token' => 'csrf-token'])->assertNotFound();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_demo_login_rejects_unknown_account(): void
    {
        config(['auth.demo.enabled' => true]);

        $this->post(route('demo.login'), ['account' => 'admin'])->assertSessionHasErrors('account');

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_demo_login_requires_post(): void
    {
        config(['auth.demo.enabled' => true]);

        $this->get('/demo/login')->assertMethodNotAllowed();
        $this->assertGuest();
    }
}
