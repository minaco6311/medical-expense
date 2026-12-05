<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PwaTest extends TestCase
{
    use RefreshDatabase;

    public function test_manifest_is_public_same_origin_and_no_store(): void
    {
        $response = $this->get('/manifest.webmanifest')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('application/manifest+json', $response->headers->get('Content-Type'));

        $manifest = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('standalone', $manifest['display']);
        $sizes = [];
        foreach ($manifest['icons'] as $icon) {
            $this->assertStringStartsWith('/icons/', $icon['src']);
            $path = public_path(ltrim($icon['src'], '/'));
            $this->assertFileExists($path);
            $image = getimagesize($path);
            $this->assertSame($icon['sizes'], $image[0].'x'.$image[1]);
            $this->assertSame('image/png', $image['mime']);
            $sizes[] = $icon['sizes'];
        }
        $this->assertEqualsCanonicalizing(['192x192', '512x512'], $sizes);
        $this->assertStringStartsWith('/', $manifest['start_url']);
        $this->assertDoesNotMatchRegularExpression('#https?://#', $response->getContent());
    }

    public function test_service_worker_is_root_scoped_no_store_and_has_no_external_urls(): void
    {
        $response = $this->get('/service-worker.js')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Service-Worker-Allowed', '/');
        $this->assertStringStartsWith('text/javascript', $response->headers->get('Content-Type'));
        $this->assertDoesNotMatchRegularExpression('#https?://#', $response->getContent());
        $this->assertStringContainsString('medical-expense-public-', $response->getContent());
    }

    public function test_offline_page_is_public_and_static(): void
    {
        $this->get('/offline')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('オフラインです')
            ->assertDontSee('csrf-token', false);
    }

    public function test_pwa_assets_do_not_start_sessions(): void
    {
        foreach (['/manifest.webmanifest', '/service-worker.js', '/offline'] as $path) {
            $this->get($path)->assertOk()
                ->assertCookieMissing(config('session.cookie'));
            $this->assertFalse($this->app['request']->hasSession());
        }
    }

    public function test_layout_links_manifest_and_marks_auth_state(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('<link rel="manifest" href="/manifest.webmanifest">', false)
            ->assertSee('<meta name="auth-state" content="0">', false);

        $user = User::create(['name' => '合成ユーザー', 'email' => 'pwa@example.test']);
        $this->actingAs($user)->get(route('home'))
            ->assertSee('<meta name="auth-state" content="1">', false)
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_logout_expires_server_session_and_back_navigation_is_denied(): void
    {
        $user = User::create(['name' => '合成ユーザー', 'email' => 'pwa@example.test']);
        $this->actingAs($user)->get(route('expenses.index'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->post(route('logout'))->assertRedirect(route('login'));

        $this->assertGuest();
        $this->get(route('expenses.index'))
            ->assertRedirect(route('login'))
            ->assertHeader('Cache-Control', 'no-store, private');
    }
}
