<?php

namespace Tests\Feature\Security;

use App\Models\ReceiptDraft;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Backup\BackupTestCase;

/**
 * 全機能（マスタ・医療費・年度・画像・OCR 下書き・補填・集計・Excel・バックアップ・復元）の認可レビュー。
 * 認証が必要な全ルートを機械的に列挙し、未認証・別アカウント・CSRF・no-store・XSS・不正入力・レート制限を確かめる。
 * 外部ネットワークは使わない（合成データのみ）。
 */
class FullAccessSecurityTest extends BackupTestCase
{
    private const XSS = '<script>alert("xss")</script>';

    /** @var array<string, int|string> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAlice();
        $this->seedBob();

        $this->ids = [
            'expense' => $this->alice->medicalExpenses()->where('paid_amount', 5000)->firstOrFail()->id,
            'record' => $this->aliceMember->id,
            'draft' => ReceiptDraft::query()->where('owner_id', $this->alice->id)->firstOrFail()->id,
            'compensation' => $this->alice->compensations()->firstOrFail()->id,
            'year' => 2026,
        ];
    }

    /** @return list<array{method: string, uri: string, route: LaravelRoute, params: bool}> */
    private function protectedRoutes(): array
    {
        $out = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array('auth', $route->gatherMiddleware(), true)) {
                continue;
            }
            $method = collect($route->methods())->first(fn (string $m) => $m !== 'HEAD');
            $uri = preg_replace_callback('/\{(\w+)\??\}/', function (array $m) use ($route): string {
                if ($m[1] === 'record' && str_starts_with($route->uri(), 'medical-providers')) {
                    return (string) $this->aliceProvider->id;
                }

                return (string) $this->ids[$m[1]];
            }, $route->uri());
            $out[] = ['method' => $method, 'uri' => '/'.$uri, 'route' => $route, 'params' => str_contains($route->uri(), '{')];
        }
        $this->assertGreaterThan(40, count($out), 'ルートの列挙に失敗している');

        return $out;
    }

    /** @return array<string, mixed> 全所有者のデータ・ファイルの状態。 */
    private function state(): array
    {
        return [
            $this->snapshot($this->alice), $this->snapshot($this->bob),
            $this->rowCounts($this->alice), $this->rowCounts($this->bob),
            $this->files(),
        ];
    }

    // ---- 未認証 -----------------------------------------------------------------------------------

    public function test_guests_are_refused_on_every_protected_route_with_no_side_effects(): void
    {
        $before = $this->state();

        foreach ($this->protectedRoutes() as $r) {
            $response = $this->call($r['method'], $r['uri']);

            $this->assertSame(302, $response->getStatusCode(), $r['method'].' '.$r['uri']);
            $this->assertSame(route('login'), $response->headers->get('Location'), $r['uri']);
            $this->assertSame('no-store, private', $response->headers->get('Cache-Control'), $r['uri']);
        }

        $this->assertEquals($before, $this->state());
    }

    public function test_guest_json_requests_get_401_not_data(): void
    {
        foreach (['/family-members/candidates', '/medical-providers/candidates', '/expenses/'.$this->ids['expense'].'/receipt'] as $uri) {
            $this->getJson($uri)->assertUnauthorized();
        }
    }

    // ---- 別アカウント -------------------------------------------------------------------------------

    public function test_another_account_cannot_read_or_change_anything_by_guessing_ids(): void
    {
        $before = $this->state();

        foreach ($this->protectedRoutes() as $r) {
            if (! $r['params'] || str_starts_with($r['uri'], '/years/')) {
                continue;
            }
            $response = $this->actingAs($this->bob)->call($r['method'], $r['uri']);

            $this->assertContains($response->getStatusCode(), $r['method'] === 'GET' ? [403, 404] : [403, 404, 302, 422], $r['method'].' '.$r['uri']);
            foreach (['合成メモ', '合成給付', '合成駅', '合成花子', '合成クリニック'] as $secret) {
                $this->assertStringNotContainsString($secret, (string) $response->getContent(), $r['uri']);
            }
        }

        $this->assertEquals($before, $this->state(), '別アカウントの操作で状態が変わった');
    }

    public function test_receipt_media_is_served_only_to_the_owner_and_never_cached(): void
    {
        $uri = '/expenses/'.$this->ids['expense'].'/receipt';

        $own = $this->actingAs($this->alice)->get($uri);
        $own->assertOk();
        $this->assertStringContainsString('no-store', (string) $own->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $own->headers->get('X-Content-Type-Options'));

        $this->actingAs($this->bob)->get($uri)->assertNotFound();
        $this->actingAs($this->bob)->get($uri.'/preview')->assertNotFound();

        $this->flushSession();
        auth()->logout();
        $this->get($uri)->assertRedirect(route('login'));
        $this->get($uri.'/preview')->assertRedirect(route('login'));
    }

    public function test_foreign_ids_inside_form_bodies_are_rejected_without_side_effects(): void
    {
        $before = $this->state();

        // bob のフォームに alice のマスタ ID を紛れ込ませる。
        $this->actingAs($this->bob)->post(route('expenses.store'), $this->medicalPayload([
            'family_member_id' => (string) $this->aliceMember->id,
            'medical_provider_id' => (string) $this->aliceProvider->id,
        ]))->assertSessionHasErrors();

        // bob の補填の配賦に alice の医療費 ID を指定する。
        $bobCompensation = $this->bob->compensations()->create(['target_year' => 2026, 'kind' => 'actual', 'amount' => 100]);
        $this->actingAs($this->bob)->put(route('compensations.allocations.update', $bobCompensation), [
            'allocations' => [['medical_expense_id' => $this->ids['expense'], 'amount' => 100]],
        ])->assertStatus(302);

        $after = $this->state();
        $this->assertEquals($before[0], $after[0], 'alice のデータが変わった');
        $this->assertSame(0, DB::table('compensation_allocations')->where('owner_id', $this->bob->id)->count());
        $this->assertSame($before[3]['medical_expenses'], $after[3]['medical_expenses']);
    }

    public function test_restore_confirmation_data_cannot_be_used_by_another_account_or_without_a_session(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $this->wipe($this->bob);

        $this->actingAs($this->alice)->post(route('backup.preview'), [
            'backup_file' => UploadedFile::fake()->createWithContent('b.zip', $bytes), 'backup_password' => self::PW,
        ])->assertOk();
        $pending = session('backup.restore');
        $this->assertIsArray($pending);
        $staged = array_values(array_filter($this->files(), fn ($f) => str_starts_with($f, 'backups/')));
        $this->assertCount(1, $staged);

        // bob が alice のトークンを自分のセッションに入れても、また何も無いセッションでも復元されない。
        $body = ['token' => $pending['token'], 'backup_password' => self::PW, 'confirm' => '1'];
        $this->actingAs($this->bob)->withSession(['backup.restore' => $pending])->post(route('backup.restore'), $body);
        $this->actingAs($this->bob)->flushSession();
        $this->actingAs($this->bob)->post(route('backup.restore'), $body);

        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->bob->id)->count());
        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
        $this->assertContains($staged[0], $this->files(), 'alice の確認待ちファイルは bob の操作で消えない');
    }

    // ---- CSRF / no-store ----------------------------------------------------------------------------

    public function test_every_state_changing_route_requires_a_csrf_token_outside_unit_test_mode(): void
    {
        $this->app['env'] = 'production';
        $before = $this->state();
        $checked = 0;

        foreach ($this->protectedRoutes() as $r) {
            if ($r['method'] === 'GET') {
                continue;
            }
            $this->actingAs($this->alice)->call($r['method'], $r['uri'])->assertStatus(419);
            $checked++;
        }

        $this->assertGreaterThan(20, $checked);
        $this->assertEquals($before, $this->state());
    }

    public function test_login_entry_points_require_csrf_and_have_no_side_effects(): void
    {
        config(['auth.demo.enabled' => true]);
        $this->app['env'] = 'production';

        foreach (['auth.google.redirect', 'demo.login', 'logout'] as $name) {
            $this->post(route($name), ['account' => 'a'])->assertStatus(419);
        }
        $this->assertGuest();
        $this->assertSame(0, DB::table('users')->whereIn('email', ['demo-a@example.test'])->count());
    }

    public function test_every_readable_page_is_no_store_and_not_sniffable(): void
    {
        foreach ($this->protectedRoutes() as $r) {
            if ($r['method'] !== 'GET') {
                continue;
            }
            $response = $this->actingAs($this->alice)->get($r['uri']);

            $this->assertLessThan(500, $response->getStatusCode(), $r['uri']);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $r['uri']);
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'), $r['uri']);
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $r['uri']);
            $this->assertSame('DENY', $response->headers->get('X-Frame-Options'), $r['uri']);
        }
    }

    // ---- XSS ----------------------------------------------------------------------------------------

    public function test_user_supplied_text_is_escaped_on_every_page(): void
    {
        $member = $this->alice->familyMembers()->create(['name' => self::XSS, 'color' => '#444444']);
        $provider = $this->alice->medicalProviders()->create(['name' => self::XSS, 'type' => 'hospital']);
        $expense = $this->createExpense([
            'notes' => self::XSS, 'family_member_id' => $member->id, 'medical_provider_id' => $provider->id,
        ]);
        $this->createExpense(['kind' => 'transit', 'transit_route' => self::XSS, 'transit_direction' => 'one_way', 'paid_amount' => 100, 'categories' => ['other']]);
        $this->alice->compensations()->create(['target_year' => 2026, 'kind' => 'actual', 'amount' => 10, 'notes' => self::XSS]);

        $q = rawurlencode(self::XSS);
        $pages = [
            '/expenses', '/expenses?q='.$q, '/expenses?from='.$q.'&category='.$q, '/expenses/'.$expense->id, '/expenses/'.$expense->id.'/edit',
            '/expenses/create', '/family-members', '/family-members/'.$member->id.'/edit', '/medical-providers',
            '/medical-providers/'.$provider->id.'/edit', '/compensations', '/compensations/create',
            '/compensations/'.$this->ids['compensation'].'/allocations', '/summary', '/summary?year='.$q, '/summary/export',
            '/drafts', '/years', '/backup', '/',
        ];

        foreach ($pages as $page) {
            $response = $this->actingAs($this->alice)->get($page);
            $this->assertLessThan(500, $response->getStatusCode(), $page);
            $this->assertStringNotContainsString(self::XSS, (string) $response->getContent(), $page);
            $this->assertStringNotContainsString('<script>alert', (string) $response->getContent(), $page);
        }

        // 検証エラーで戻る入力値の再表示も、エスケープされる。
        $response = $this->actingAs($this->alice)->followingRedirects()->post(route('expenses.store'), $this->medicalPayload([
            'notes' => self::XSS, 'paid_amount' => 'abc',
        ]));
        $this->assertStringNotContainsString(self::XSS, (string) $response->getContent());
    }

    // ---- 不正入力（例外にならない） -------------------------------------------------------------------

    public function test_malformed_input_is_rejected_cleanly_never_as_a_server_error(): void
    {
        $garbage = [
            'kind' => ['x'], 'status' => ['x'], 'family_member_id' => ['1'], 'medical_provider_id' => 'abc', 'paid_on' => ['2026-01-01'],
            'paid_amount' => ['1'], 'eligible_amount' => '9'.str_repeat('9', 40), 'categories' => 'treatment', 'notes' => ['n'],
            'request_id' => ['r'], 'name' => ['n'], 'type' => ['t'], 'year' => ['2026'], 'target_year' => 'x', 'amount' => ['1'],
            'color' => ['#000000'], 'excel_name' => ['e'], 'allocations' => 'oops', 'account' => ['a'], 'backup_password' => ['p'],
            'backup_file' => 'not-a-file', 'token' => ['t'], 'confirm' => ['1'], 'files' => 'x', 'operation_id' => ['o'],
            'mode' => ['summary'], 'q' => str_repeat('あ', 5000),
        ];
        $targets = [
            ['POST', route('expenses.store', absolute: false)], ['PUT', '/expenses/'.$this->ids['expense']],
            ['POST', route('family-members.store', absolute: false)], ['PUT', '/family-members/'.$this->aliceMember->id],
            ['POST', route('medical-providers.store', absolute: false)], ['PUT', '/medical-providers/'.$this->aliceProvider->id],
            ['POST', route('compensations.store', absolute: false)], ['PUT', '/compensations/'.$this->ids['compensation']],
            ['PUT', '/compensations/'.$this->ids['compensation'].'/allocations'], ['POST', route('years.store', absolute: false)],
            ['POST', route('summary.export.download', absolute: false)], ['POST', route('drafts.store', absolute: false)],
            ['POST', '/drafts/'.$this->ids['draft'].'/confirm'], ['POST', '/drafts/'.$this->ids['draft'].'/replace'],
            ['POST', '/expenses/'.$this->ids['expense'].'/receipt'], ['POST', route('backup.download', absolute: false)],
            ['POST', route('backup.restore', absolute: false)],
        ];

        foreach ($targets as [$method, $uri]) {
            $response = $this->actingAs($this->alice)->call($method, $uri, $garbage);
            $this->assertLessThan(500, $response->getStatusCode(), $method.' '.$uri);
        }

        foreach (['/expenses/abc', '/expenses/99999999999999999999999', '/family-members/-1/edit', '/drafts/0', '/years/x/file'] as $uri) {
            $this->assertContains($this->actingAs($this->alice)->get($uri)->getStatusCode(), [404, 405], $uri);
        }
        $this->assertContains($this->actingAs($this->alice)->get('/expenses', ['q' => ['a']])->getStatusCode(), [200, 302, 422]);
        $this->assertContains($this->actingAs($this->alice)->call('GET', '/expenses', ['year' => ['2026'], 'sort' => ['x']])->getStatusCode(), [200, 302, 422]);
    }

    // ---- レート制限 -----------------------------------------------------------------------------------

    public function test_login_attempts_are_rate_limited(): void
    {
        auth()->logout();
        $this->flushSession();
        config(['auth.demo.enabled' => true]);

        $last = null;
        for ($i = 0; $i < 11; $i++) {
            $last = $this->post(route('demo.login'), ['account' => 'nobody']);
        }

        $last->assertStatus(429);
        $this->assertGuest();
        $this->assertSame(0, DB::table('users')->where('email', 'like', 'demo-%')->count());
    }

    public function test_backup_preview_and_download_are_rate_limited_per_client(): void
    {
        $status = null;
        for ($i = 0; $i < 11; $i++) {
            $status = $this->actingAs($this->alice)->post(route('backup.preview'), ['backup_password' => self::PW])->getStatusCode();
        }

        $this->assertSame(429, $status);
        $this->assertSame([], array_values(array_filter($this->files(), fn ($f) => str_starts_with($f, 'backups/'))));
    }

    // ---- ログ・フラッシュ ------------------------------------------------------------------------------

    public function test_logs_and_flash_never_contain_passwords_or_medical_text(): void
    {
        $logged = [];
        Log::listen(function (MessageLogged $e) use (&$logged): void {
            $logged[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE);
        });

        $wrong = 'wrong-Password-13579';
        $this->actingAs($this->alice)->post(route('backup.preview'), [
            'backup_file' => UploadedFile::fake()->createWithContent('b.zip', 'not a zip 合成メモ'), 'backup_password' => $wrong,
        ]);
        $this->actingAs($this->alice)->post(route('backup.download'), [
            'backup_password' => $wrong, 'backup_password_confirmation' => 'different-123456789',
        ]);
        $this->actingAs($this->alice)->post(route('expenses.store'), $this->medicalPayload(['paid_amount' => 'x']));

        $flash = json_encode(session()->all(), JSON_UNESCAPED_UNICODE);
        foreach ([$wrong, 'different-123456789', '合成メモ', 'synthetic-sub-alice', $this->alice->email] as $secret) {
            $this->assertStringNotContainsString($secret, implode("\n", $logged), 'ログに残っている');
            if ($secret !== '合成メモ') {
                $this->assertStringNotContainsString($secret, (string) $flash, 'セッション（フラッシュ）に残っている');
            }
        }
    }
}
