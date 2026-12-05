<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_authenticated_user_sees_home(): void
    {
        $user = User::create(['name' => '合成ユーザー', 'email' => 'home@example.test']);

        $this->actingAs($user)->get(route('home'))
            ->assertOk()
            ->assertSee('合成ユーザー さん')
            ->assertSee(route('settings'), false);

        $this->get(route('settings'))->assertOk()->assertSee('ログアウト');
    }

    public function test_login_page_is_japanese(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('<html lang="ja">', false)
            ->assertSee('Googleでログイン');
    }

    public function test_authenticated_user_is_redirected_away_from_login(): void
    {
        $user = User::create(['name' => '合成ユーザー', 'email' => 'home@example.test']);

        $this->actingAs($user)->get(route('login'))->assertRedirect(route('home'));
    }
}
