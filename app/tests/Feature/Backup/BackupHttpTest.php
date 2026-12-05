<?php

namespace Tests\Feature\Backup;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** 画面・ダウンロード・プレビュー → 確認操作・無認可・セッション結び付け・秘密の非表示。 */
class BackupHttpTest extends BackupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAlice();
        $this->seedBob();
    }

    private function zipUpload(string $bytes, string $name = 'backup.zip'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function preview(string $bytes, string $password = self::PW, $user = null, string $name = 'backup.zip')
    {
        return $this->actingAs($user ?? $this->alice)->post(route('backup.preview'), [
            'backup_file' => $this->zipUpload($bytes, $name),
            'backup_password' => $password,
        ]);
    }

    /** @return array<string, mixed> */
    private function pending(): array
    {
        $pending = session('backup.restore');
        $this->assertIsArray($pending);

        return $pending;
    }

    private function restore(array $pending, string $password = self::PW, array $extra = [], $user = null)
    {
        return $this->actingAs($user ?? $this->alice)->withSession(['backup.restore' => $pending])->post(route('backup.restore'), [
            'token' => $pending['token'], 'backup_password' => $password, 'confirm' => '1',
        ] + $extra);
    }

    private function stagedFiles(): array
    {
        return array_values(array_filter($this->files(), fn ($f) => str_starts_with($f, 'backups/')));
    }

    private function error(): ?string
    {
        return session('errors')?->first('backup');
    }

    // ---- 無認可 ---------------------------------------------------------------------------------

    public function test_guests_cannot_reach_any_backup_route(): void
    {
        $this->get(route('backup.index'))->assertRedirect(route('login'));
        foreach (['backup.download', 'backup.preview', 'backup.restore', 'backup.cancel'] as $name) {
            $this->post(route($name))->assertRedirect(route('login'));
        }
    }

    public function test_account_without_stable_identity_sees_an_unsupported_notice(): void
    {
        $nobody = \App\Models\User::create(['name' => '識別子なし', 'email' => 'nobody@example.test']);

        $this->actingAs($nobody)->get(route('backup.index'))
            ->assertOk()
            ->assertSee('バックアップに対応していません')
            ->assertDontSee('暗号化バックアップをダウンロード');
    }

    // ---- 画面 -----------------------------------------------------------------------------------

    public function test_settings_screen_is_japanese_and_private(): void
    {
        $response = $this->actingAs($this->alice)->get(route('backup.index'));

        $response->assertOk()
            ->assertSee('バックアップと復元')
            ->assertSee('暗号化バックアップをダウンロード')
            ->assertSee('内容を検証して確認する')
            ->assertSee('パスワードはこのアプリに保存されません');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    // ---- ダウンロード -----------------------------------------------------------------------------

    public function test_download_is_a_no_store_attachment_with_a_real_encrypted_zip_and_leaves_no_temp_files(): void
    {
        $response = $this->actingAs($this->alice)->post(route('backup.download'), [
            'backup_password' => self::PW, 'backup_password_confirmation' => self::PW,
        ]);

        $response->assertOk();
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringNotContainsString('alice', (string) $response->headers->get('Content-Disposition'));

        $body = $response->streamedContent();
        $this->assertStringStartsWith("PK\x03\x04", $body);
        $this->assertSame((string) strlen($body), $response->headers->get('Content-Length'));
        $this->assertArrayHasKey('manifest.json', $this->entries($body));
        $this->assertNoTempLeft();
        $this->assertSame([], $this->stagedFiles());
    }

    public function test_download_requires_a_confirmed_long_password_and_never_echoes_it(): void
    {
        $short = 'short-pw';
        $response = $this->actingAs($this->alice)->from(route('backup.index'))->post(route('backup.download'), [
            'backup_password' => $short, 'backup_password_confirmation' => $short,
        ]);
        $response->assertRedirect(route('backup.index'))->assertSessionHasErrors('backup_password');
        $this->assertStringNotContainsString($short, json_encode(session()->all(), JSON_UNESCAPED_UNICODE));

        $mismatch = $this->actingAs($this->alice)->from(route('backup.index'))->post(route('backup.download'), [
            'backup_password' => self::PW, 'backup_password_confirmation' => 'something-else-entirely',
        ]);
        $mismatch->assertSessionHasErrors('backup_password');
        $this->assertStringNotContainsString(self::PW, json_encode(session()->all(), JSON_UNESCAPED_UNICODE));
        $this->assertSame([], session()->getOldInput('backup_password', []) ?: []);
    }

    // ---- プレビュー → 復元 ---------------------------------------------------------------------------

    public function test_preview_then_confirm_restores_in_the_same_client_session(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $before = $this->snapshot($this->bob);

        $response = $this->preview($bytes, name: '../../evil.zip');

        $response->assertOk()
            ->assertSee('復元の確認')
            ->assertSee('復元される内容')
            ->assertSee('この内容で復元する')
            ->assertSee('医療費・交通費の記録')
            ->assertDontSee(self::PW);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        // プレビューでは何も復元されない。暗号化されたままのファイルだけが private ストレージにある。
        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
        $pending = $this->pending();
        $this->assertSame(['token', 'sha256', 'expires_at', 'fingerprint', 'digest'], array_keys($pending));
        $this->assertSame(['backups/staging/'.$this->alice->id.'/'.$pending['token'].'.zip'], $this->stagedFiles());
        $this->assertSame($bytes, $this->disk()->get($this->stagedFiles()[0]));
        $this->assertStringNotContainsString(self::PW, json_encode(session()->all(), JSON_UNESCAPED_UNICODE), 'パスワードをセッションに残さない');
        $this->assertNoTempLeft();

        $this->restore($pending)
            ->assertRedirect(route('backup.index'))
            ->assertSessionHas('status');

        $this->assertSame(4, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
        $this->assertSame($before, $this->snapshot($this->bob));
        $this->assertSame([], $this->stagedFiles(), '保管した ZIP は削除される');
        $this->assertNull(session('backup.restore'));
        $this->assertNoTempLeft();
    }

    public function test_restore_requires_the_confirmation_checkbox_and_a_pending_preview(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $this->preview($bytes);
        $pending = $this->pending();

        $this->actingAs($this->alice)->withSession(['backup.restore' => $pending])->post(route('backup.restore'), [
            'token' => $pending['token'], 'backup_password' => self::PW,
        ])->assertRedirect(route('backup.index'));
        $this->assertStringContainsString('確認したこと', (string) $this->error());
        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());

        // 確認待ちが無い（別のクライアント・期限切れ）ときは実行できない。
        $this->flushSession();
        $this->actingAs($this->alice)->post(route('backup.restore'), [
            'token' => $pending['token'], 'backup_password' => self::PW, 'confirm' => '1',
        ])->assertRedirect(route('backup.index'));
        $this->assertStringContainsString('有効期限', (string) $this->error());
        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
    }

    public function test_expired_or_mismatched_pending_is_refused(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $this->preview($bytes);
        $pending = $this->pending();

        $this->restore(['expires_at' => time() - 1] + $pending)->assertRedirect(route('backup.index'));
        $this->assertStringContainsString('有効期限', (string) $this->error());

        $this->preview($bytes);
        $pending = $this->pending();
        $this->actingAs($this->alice)->withSession(['backup.restore' => $pending])->post(route('backup.restore'), [
            'token' => str_repeat('a', 32), 'backup_password' => self::PW, 'confirm' => '1',
        ])->assertRedirect(route('backup.index'));
        $this->assertStringContainsString('有効期限', (string) $this->error());

        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
        $this->assertSame([], $this->stagedFiles(), '失敗時も保管ファイルを残さない');
    }

    public function test_another_user_cannot_use_a_pending_restore_of_someone_else(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $this->wipe($this->bob);
        $this->preview($bytes);
        $pending = $this->pending();

        $this->restore($pending, user: $this->bob)->assertRedirect(route('backup.index'));

        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->bob->id)->count());
        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
    }

    public function test_another_accounts_backup_is_refused_at_preview_without_storing_it(): void
    {
        $bobs = $this->backupBytes($this->bob);

        $this->preview($bobs)->assertRedirect(route('backup.index'));

        $this->assertStringContainsString('別のアカウント', (string) $this->error());
        $this->assertSame([], $this->stagedFiles());
        $this->assertNull(session('backup.restore'));
    }

    public function test_wrong_password_at_preview_and_at_restore_never_leak_secrets(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $wrong = 'wrong-Password-98765';

        $response = $this->preview($bytes, $wrong);
        $response->assertRedirect(route('backup.index'));
        $this->assertStringContainsString('パスワードが違う', (string) $this->error());
        $this->assertSame([], $this->stagedFiles());
        $this->assertNull(session('backup.restore'));

        $shown = $this->actingAs($this->alice)->get(route('backup.index'))->getContent();
        foreach ([$wrong, self::PW, 'synthetic-sub-alice', $this->scratch, $this->tempRoot] as $secret) {
            $this->assertStringNotContainsString($secret, $shown.json_encode(session()->all(), JSON_UNESCAPED_UNICODE));
        }

        $this->preview($bytes);
        $pending = $this->pending();
        $this->restore($pending, $wrong)->assertRedirect(route('backup.index'));
        $this->assertStringContainsString('パスワードが違う', (string) $this->error());
        $this->assertStringNotContainsString($wrong, (string) $this->error());
        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
        $this->assertSame([], $this->stagedFiles());
        $this->assertNoTempLeft();
    }

    public function test_tampered_upload_and_tampered_staged_file_are_refused(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);

        // アップロード時の改ざん
        $tampered = $bytes;
        $tampered[intdiv(strlen($tampered), 2)] = chr(ord($tampered[intdiv(strlen($tampered), 2)]) ^ 0xFF);
        $this->preview($tampered)->assertRedirect(route('backup.index'));
        $this->assertNotNull($this->error());
        $this->assertSame([], $this->stagedFiles());

        // プレビュー後に保管ファイルが差し替えられた
        $this->preview($bytes);
        $pending = $this->pending();
        $this->disk()->put($this->stagedFiles()[0], $bytes.'x');
        $this->restore($pending)->assertRedirect(route('backup.index'));
        $this->assertStringContainsString('一致しません', (string) $this->error());
        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
        $this->assertSame([], $this->stagedFiles());
    }

    public function test_data_changed_between_preview_and_confirm_is_refused(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $this->preview($bytes);
        $pending = $this->pending();

        $this->alice->calendarYears()->create(['year' => 2026]);
        $this->restore($pending)->assertRedirect(route('backup.index'));

        $this->assertStringContainsString('変更されました', (string) $this->error());
        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
    }

    public function test_preview_lists_conflicts_and_offers_no_restore_button(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->alice->medicalExpenses()->where('paid_amount', 5000)->firstOrFail()->forceFill(['paid_amount' => 9999, 'eligible_amount' => 9999])->save();

        $this->preview($bytes)
            ->assertOk()
            ->assertSee('競合')
            ->assertSee('現在と異なります')
            ->assertSee('取りやめる')
            ->assertDontSee('この内容で復元する');
    }

    public function test_filed_year_confirmation_is_requested_on_the_preview(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $this->registerYear(2025, filed: true);

        $this->preview($bytes)->assertOk()->assertSee('申告済みの年度（2025年）')->assertSee('confirm_filed', false);
        $pending = $this->pending();

        $this->restore($pending)->assertRedirect(route('backup.index'));
        $this->assertStringContainsString('申告済み', (string) $this->error());
        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());

        $this->preview($bytes);
        $this->restore($this->pending(), extra: ['confirm_filed' => '1'])->assertSessionHas('status');
        $this->assertSame(4, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
    }

    public function test_cancel_removes_the_staged_file(): void
    {
        $this->preview($this->backupBytes($this->alice));
        $this->assertCount(1, $this->stagedFiles());

        $this->actingAs($this->alice)->post(route('backup.cancel'))->assertRedirect(route('backup.index'));

        $this->assertSame([], $this->stagedFiles());
        $this->assertNull(session('backup.restore'));
    }

    public function test_upload_field_is_validated(): void
    {
        $this->actingAs($this->alice)->post(route('backup.preview'), ['backup_password' => self::PW])
            ->assertSessionHasErrors('backup_file');
        $this->actingAs($this->alice)->post(route('backup.preview'), ['backup_file' => 'not-a-file', 'backup_password' => self::PW])
            ->assertSessionHasErrors('backup_file');
        $this->actingAs($this->alice)->post(route('backup.preview'), ['backup_file' => $this->zipUpload('x')])
            ->assertSessionHasErrors('backup_password');

        // 壊れたファイルは固定の文言で断る。
        $this->preview('this is not a zip')->assertRedirect(route('backup.index'));
        $this->assertNotNull($this->error());
        $this->assertSame([], $this->stagedFiles());
        $this->assertNoTempLeft();
    }

    public function test_stale_work_directories_are_swept(): void
    {
        $stale = $this->tempRoot.'/medical-backup-'.str_repeat('a', 32);
        mkdir($stale, 0700);
        file_put_contents($stale.'/leftover.zip', 'x');
        touch($stale, time() - 7200);

        $this->actingAs($this->alice)->get(route('backup.index'))->assertOk();
        $this->actingAs($this->alice)->post(route('backup.download'), [
            'backup_password' => self::PW, 'backup_password_confirmation' => self::PW,
        ])->streamedContent();

        $this->assertDirectoryDoesNotExist($stale);
        $this->assertNoTempLeft();
    }
}
