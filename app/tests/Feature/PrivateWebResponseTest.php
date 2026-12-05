<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PrivateWebResponseTest extends TestCase
{
    use RefreshDatabase;

    public function test_html_and_candidates_are_private_even_on_auth_redirects(): void
    {
        $this->get('/family-members/candidates')
            ->assertRedirect(route('login'))
            ->assertHeader('Cache-Control', 'no-store, private');

        $user = User::create(['name' => '合成テスト', 'email' => 'cache-check@example.test']);
        $this->actingAs($user)->get('/expenses')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->getJson('/family-members/candidates')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
