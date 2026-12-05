<?php

namespace Tests\Feature\Backup;

use App\Models\CompensationAllocation;
use App\Models\ExcelExport;
use App\Models\MedicalExpense;
use App\Models\ReceiptDraft;
use App\Models\User;
use App\Services\Backup\BackupException;
use App\Services\Backup\BackupExporter;
use App\Services\Backup\BackupRestorer;
use App\Services\Backup\BackupSnapshot;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Receipts\ReceiptTestCase;
use ZipArchive;

/**
 * バックアップ／復元テストの共通基盤（合成データのみ）。実際の AES-256 ZIP と実画像を使う。
 * 一時ディレクトリは専用のテスト用フォルダに向け、終了後に空であることを確認できるようにする。
 */
abstract class BackupTestCase extends ReceiptTestCase
{
    protected const PW = 'synthetic-Passphrase-42';

    protected string $tempRoot;

    protected string $scratch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice->forceFill(['google_sub' => 'synthetic-sub-alice', 'email_verified_at' => now()])->save();
        $this->bob->forceFill(['google_sub' => 'synthetic-sub-bob', 'email_verified_at' => now()])->save();
        config(['services.google.allowed_emails' => [$this->alice->email, $this->bob->email]]);

        $base = sys_get_temp_dir().'/medical-backup-test-'.bin2hex(random_bytes(6));
        $this->tempRoot = $base.'-tmp';
        $this->scratch = $base.'-scratch';
        mkdir($this->tempRoot, 0700, true);
        mkdir($this->scratch, 0700, true);
        config(['backup.temp_root' => $this->tempRoot]);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempRoot);
        (new Filesystem)->deleteDirectory($this->scratch);

        parent::tearDown();
    }

    protected function assertNoTempLeft(): void
    {
        $this->assertSame([], array_values(array_diff(scandir($this->tempRoot) ?: [], ['.', '..'])), '一時ファイルが残っている');
    }

    // ---- 合成データ ---------------------------------------------------------------------------

    /** alice の全年度・確定/下書き/ゴミ箱・申告済み・画像・補填・配賦・履歴を作る。 */
    protected function seedAlice(): void
    {
        $this->registerYear(2025, filed: true);
        $this->registerYear(2026);

        $archived = $this->alice->familyMembers()->create(['name' => '合成次郎', 'excel_name' => '次郎', 'color' => '#333333']);
        $archived->archive();

        $confirmed = $this->createExpense(['paid_on' => '2026-03-05', 'paid_amount' => 5000, 'notes' => '合成メモ']);
        $confirmed->forceFill(['request_id' => (string) Str::uuid()])->save();

        $trashed = $this->createExpense(['paid_on' => '2025-05-01', 'paid_amount' => 3000, 'family_member_id' => $archived->id]);
        $trashed->delete();

        $draft = $this->createExpense([
            'status' => 'draft', 'paid_on' => null, 'paid_amount' => null, 'family_member_id' => null,
            'medical_provider_id' => null, 'categories' => null,
        ]);

        $transit = $this->createExpense([
            'kind' => 'transit', 'transit_route' => '合成駅〜合成病院前', 'transit_direction' => 'one_way',
            'paid_on' => '2026-04-01', 'paid_amount' => 640, 'categories' => ['other'],
        ]);

        $this->attached($confirmed, null, 'jpeg', 80, 40);
        $receipt = $this->attached($draft, null, 'png', 60, 30);
        $this->attached($transit, null, 'webp', 50, 50);

        (new ReceiptDraft)->forceFill([
            'owner_id' => $this->alice->id, 'medical_expense_id' => $draft->id, 'operation_id' => (string) Str::uuid(),
            'ordinal' => 0, 'state' => 'completed', 'receipt_uuid' => $receipt->uuid,
            'candidates' => ['amount' => [1200]], 'attempts' => 1,
        ])->save();

        $compensation = $this->alice->compensations()->create(['target_year' => 2026, 'kind' => 'actual', 'amount' => 2000, 'notes' => '合成給付']);
        (new CompensationAllocation)->forceFill([
            'owner_id' => $this->alice->id, 'compensation_id' => $compensation->id,
            'medical_expense_id' => $confirmed->id, 'amount' => 1500,
        ])->save();

        (new ExcelExport)->forceFill([
            'owner_id' => $this->alice->id, 'target_year' => 2026, 'mode' => 'summary', 'row_count' => 3, 'exported_at' => '2026-12-01 09:00:00',
        ])->save();
    }

    /** bob の最小データ（alice のバックアップ・復元で変化しないことの確認用）。 */
    protected function seedBob(): void
    {
        $this->registerYear(2026, owner: $this->bob);
        $this->createExpense(['paid_amount' => 777], $this->bob);
    }

    /** @return array<string, list<array<string, mixed>>> */
    protected function snapshot(User $user): array
    {
        return BackupSnapshot::capture($user);
    }

    /** 所有者のデータと画像ファイルをすべて消す（復元先を空にする）。 */
    protected function wipe(User $user): void
    {
        $id = $user->getKey();
        foreach (['compensation_allocations', 'compensations', 'receipt_drafts', 'receipts', 'receipt_deletions', 'medical_expenses',
            'family_members', 'medical_providers', 'calendar_years', 'excel_exports'] as $table) {
            DB::table($table)->where('owner_id', $id)->delete();
        }
        $this->disk()->deleteDirectory('receipts/'.$id);
    }

    // ---- バックアップの作成・読み出し・偽造 ---------------------------------------------------------

    protected function backupBytes(User $user, string $password = self::PW): string
    {
        $made = app(BackupExporter::class)->export($user, $password);
        $bytes = (string) file_get_contents($made['path']);
        $made['temp']->remove();

        return $bytes;
    }

    /** @return array<string, string> エントリ名 => 復号した中身 */
    protected function entries(string $zipBytes, string $password = self::PW): array
    {
        $path = $this->scratchFile($zipBytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::RDONLY));
        $zip->setPassword($password);

        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $out[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $out;
    }

    protected function scratchFile(string $bytes): string
    {
        $path = $this->scratch.'/'.bin2hex(random_bytes(8)).'.zip';
        file_put_contents($path, $bytes);

        return $path;
    }

    /** @param array<string, string> $entries */
    protected function buildZip(array $entries, ?string $password = self::PW, int $method = ZipArchive::EM_AES_256): string
    {
        $path = $this->scratch.'/'.bin2hex(random_bytes(8)).'.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL));
        if ($password !== null) {
            $zip->setPassword($password);
        }
        foreach ($entries as $name => $bytes) {
            $this->assertTrue($zip->addFromString($name, $bytes));
            if ($password !== null) {
                $this->assertTrue($zip->setEncryptionName($name, $method, $password));
            }
        }
        $this->assertTrue($zip->close());

        return (string) file_get_contents($path);
    }

    /**
     * 本物のバックアップを分解し、一部を書き換えて作り直す（manifest の件数・ハッシュは既定で整合させる）。
     *
     * @param  array{data?: callable, manifest?: callable, files?: callable, keep_files?: bool, password?: ?string, method?: int, resign?: bool}  $opts
     */
    protected function forge(User $user, array $opts = []): string
    {
        $entries = $this->entries($this->backupBytes($user));
        $manifest = json_decode($entries['manifest.json'], true);
        $data = json_decode($entries['data.json'], true);
        $files = array_diff_key($entries, ['manifest.json' => 1, 'data.json' => 1]);

        if (isset($opts['data'])) {
            $data = $opts['data']($data);
        }
        if (isset($opts['files'])) {
            $files = $opts['files']($files);
        }

        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $dataJson = json_encode($data, $flags);
        $manifest['counts'] = array_map('count', $data);
        $manifest['data'] = ['entry' => 'data.json', 'size' => strlen($dataJson), 'sha256' => hash('sha256', $dataJson)];
        if (! ($opts['keep_files'] ?? false)) {
            $manifest['files'] = [];
            foreach ($files as $name => $bytes) {
                $manifest['files'][] = ['entry' => $name, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
            }
        }
        if (isset($opts['manifest'])) {
            $manifest = $opts['manifest']($manifest);
        }
        if ($opts['resign'] ?? true) {
            $manifest['signature'] = \App\Services\Backup\BackupIdentity::signManifest($manifest);
        }

        return $this->buildZip(
            ['manifest.json' => json_encode($manifest, $flags), 'data.json' => $dataJson] + $files,
            array_key_exists('password', $opts) ? $opts['password'] : self::PW,
            $opts['method'] ?? ZipArchive::EM_AES_256,
        );
    }

    // ---- サービス経由の検証・復元 -------------------------------------------------------------------

    /** @return array<string, mixed> */
    protected function previewOf(string $bytes, ?User $user = null, string $password = self::PW): array
    {
        return app(BackupRestorer::class)->preview($user ?? $this->alice, $this->scratchFile($bytes), $password);
    }

    /** @return array<string, int> */
    protected function restoreOf(string $bytes, ?User $user = null, string $password = self::PW, bool $confirmFiled = false): array
    {
        $user ??= $this->alice;
        $path = $this->scratchFile($bytes);
        $plan = app(BackupRestorer::class)->preview($user, $path, $password);

        return app(BackupRestorer::class)->restore($user, $path, $password, $plan['fingerprint'], $confirmFiled);
    }

    protected function assertRejected(string $bytes, ?string $messagePart = null, ?User $user = null, string $password = self::PW): void
    {
        try {
            $this->previewOf($bytes, $user, $password);
        } catch (BackupException $e) {
            if ($messagePart !== null) {
                $this->assertStringContainsString($messagePart, $e->getMessage());
            }
            $this->assertStringNotContainsString($password, $e->getMessage());
            $this->assertStringNotContainsString($this->scratch, $e->getMessage());

            return;
        }

        $this->fail('不正なバックアップが受理された');
    }

    /** @return array<string, int> 所有者ごとの行数（ゴミ箱を含む）。 */
    protected function rowCounts(User $user): array
    {
        $out = [];
        foreach (['calendar_years', 'family_members', 'medical_providers', 'medical_expenses', 'receipts', 'receipt_drafts',
            'compensations', 'compensation_allocations', 'excel_exports'] as $table) {
            $out[$table] = DB::table($table)->where('owner_id', $user->getKey())->count();
        }

        return $out;
    }

    protected function expenseByUuid(string $uuid): MedicalExpense
    {
        return MedicalExpense::withTrashed()->where('uuid', $uuid)->firstOrFail();
    }
}
