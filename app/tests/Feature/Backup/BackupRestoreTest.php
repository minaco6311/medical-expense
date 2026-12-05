<?php

namespace Tests\Feature\Backup;

use App\Models\Receipt;
use App\Models\ReceiptDraft;
use App\Services\Backup\BackupException;
use App\Services\Backup\BackupRestorer;
use App\Services\Receipts\ReceiptStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;

/** 復元の意味（全年度・画像・競合・所有者・失敗時の整合）。サービス層で、実際の AES ZIP と実画像を使う。 */
class BackupRestoreTest extends BackupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAlice();
        $this->seedBob();
    }

    /** 行の並びに依存しない比較用（uuid 等で復元された順序が違ってもよい）。 */
    private function canon(array $snapshot): array
    {
        foreach ($snapshot as $section => $rows) {
            $encoded = array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $rows);
            sort($encoded);
            $snapshot[$section] = $encoded;
        }

        return $snapshot;
    }

    public function test_restore_into_an_emptied_account_brings_back_everything(): void
    {
        $before = $this->snapshot($this->alice);
        $bobBefore = $this->snapshot($this->bob);
        $bytes = $this->backupBytes($this->alice);
        $oldKeys = Receipt::query()->where('owner_id', $this->alice->id)->pluck('storage_key')->all();
        $this->wipe($this->alice);
        $this->assertSame([], $this->files());

        $added = $this->restoreOf($bytes);

        $this->assertSame(['years' => 2, 'family_members' => 2, 'medical_providers' => 1, 'expenses' => 4, 'receipts' => 3,
            'drafts' => 1, 'compensations' => 1, 'allocations' => 1, 'exports' => 1], $added);
        $this->assertSame($this->canon($before), $this->canon($this->snapshot($this->alice)));
        $this->assertSame($this->canon($bobBefore), $this->canon($this->snapshot($this->bob)), '他の所有者は変化しない');

        // 数値 ID ではなく uuid で結ばれている（外部キーが同じ所有者のものを指す）。
        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->whereNotNull('family_member_id')
            ->whereNotIn('family_member_id', DB::table('family_members')->where('owner_id', $this->alice->id)->select('id'))->count());

        // ゴミ箱・申告済み・アーカイブが保たれる。
        $this->assertSame(1, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->whereNotNull('deleted_at')->count());
        $this->assertNotNull(DB::table('calendar_years')->where('owner_id', $this->alice->id)->where('year', 2025)->value('filed_at'));
        $this->assertNull(DB::table('calendar_years')->where('owner_id', $this->alice->id)->where('year', 2026)->value('filed_at'));
        $this->assertSame(1, DB::table('family_members')->where('owner_id', $this->alice->id)->whereNotNull('archived_at')->count());

        // 画像は新しいサーバー生成のキーに書かれ、中身（SHA-256）が一致し、縮小画像も読める。
        $receipts = Receipt::query()->where('owner_id', $this->alice->id)->get();
        $this->assertCount(3, $receipts);
        foreach ($receipts as $receipt) {
            $this->assertTrue(ReceiptStorage::keyBelongsTo($receipt->storage_key, $this->alice->id));
            $this->assertTrue(ReceiptStorage::keyBelongsTo($receipt->preview_key, $this->alice->id));
            $this->assertNotContains($receipt->storage_key, $oldKeys);
            $this->assertSame($receipt->hash, hash('sha256', $this->disk()->get($receipt->storage_key)));
            $this->assertNotFalse(getimagesizefromstring($this->disk()->get($receipt->preview_key)));
        }
        $this->assertCount(6, $this->files());
        $this->assertNoTempLeft();
    }

    public function test_backup_round_trip_preserves_new_ocr_candidates_and_preferred_values(): void
    {
        $candidates = [
            'provider' => ['標本診療所'], 'patient' => ['合成花子'], 'amount' => [1200],
            'date' => ['2026-03-05', '2026-03-01'], 'category' => ['treatment'],
            'preferred_date' => '2026-03-05', 'preferred_category' => 'treatment', 'amount_requires_review' => true,
        ];
        ReceiptDraft::query()->ownedBy($this->alice)->sole()->forceFill(['candidates' => $candidates])->save();

        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $this->restoreOf($bytes);

        $restored = ReceiptDraft::query()->ownedBy($this->alice)->sole()->candidates;
        $this->assertSame($candidates, $restored);
    }

    public function test_restoring_twice_adds_nothing_the_second_time(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $this->restoreOf($bytes);
        $counts = $this->rowCounts($this->alice);
        $files = $this->files();

        $plan = $this->previewOf($bytes);
        $this->assertSame(0, array_sum(array_column($plan['counts'], 'new')));
        $this->assertSame(0, $plan['conflict_total']);

        $added = $this->restoreOf($bytes);

        $this->assertSame(0, array_sum($added));
        $this->assertSame($counts, $this->rowCounts($this->alice));
        $this->assertSame($files, $this->files(), '同じ画像のファイルを増やさない');
    }

    public function test_restoring_into_the_unchanged_account_is_a_no_op(): void
    {
        $before = $this->snapshot($this->alice);
        $files = $this->files();

        $this->assertSame(0, array_sum($this->restoreOf($this->backupBytes($this->alice))));

        $this->assertSame($before, $this->snapshot($this->alice));
        $this->assertSame($files, $this->files());
    }

    public function test_only_missing_records_are_added_and_existing_ones_are_untouched(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $before = $this->snapshot($this->alice);

        // 確定済みの記録（画像・配賦つき）だけをこのアカウントから消す。
        $target = $this->alice->medicalExpenses()->where('paid_amount', 5000)->firstOrFail();
        DB::table('compensation_allocations')->where('medical_expense_id', $target->id)->delete();
        DB::table('receipts')->where('medical_expense_id', $target->id)->delete();
        DB::table('medical_expenses')->where('id', $target->id)->delete();
        $filesBefore = count($this->files());

        $added = $this->restoreOf($bytes);

        $this->assertSame(['years' => 0, 'family_members' => 0, 'medical_providers' => 0, 'expenses' => 1, 'receipts' => 1,
            'drafts' => 0, 'compensations' => 0, 'allocations' => 1, 'exports' => 0], $added);
        $this->assertSame($this->canon($before), $this->canon($this->snapshot($this->alice)));
        $this->assertCount($filesBefore + 2, $this->files());
    }

    public function test_differing_existing_data_is_reported_as_conflict_and_never_overwritten(): void
    {
        $bytes = $this->backupBytes($this->alice);

        $expense = $this->alice->medicalExpenses()->where('paid_amount', 5000)->firstOrFail();
        $expense->forceFill(['paid_amount' => 9999, 'eligible_amount' => 9999])->save();
        $this->alice->familyMembers()->where('name', '合成花子')->firstOrFail()->forceFill(['name' => '改名済み'])->save();

        $before = $this->snapshot($this->alice);
        $files = $this->files();

        $plan = $this->previewOf($bytes);
        $this->assertGreaterThanOrEqual(2, $plan['conflict_total']);
        $this->assertSame(1, $plan['counts']['expenses']['conflict']);
        $this->assertSame(1, $plan['counts']['family_members']['conflict']);
        $this->assertNotEmpty(array_filter($plan['conflicts'], fn ($m) => str_contains($m, '現在と異なります')));

        try {
            $this->restoreOf($bytes);
            $this->fail('競合があるのに復元された');
        } catch (BackupException $e) {
            $this->assertStringContainsString('競合', $e->getMessage());
        }

        $this->assertSame($before, $this->snapshot($this->alice), '黙って上書きしない');
        $this->assertSame($files, $this->files());
        $this->assertSame(1, $this->alice->medicalExpenses()->where('paid_amount', 9999)->count());
        $this->assertSame(0, $this->alice->medicalExpenses()->where('paid_amount', 5000)->count());
    }

    public function test_a_different_receipt_on_the_same_record_is_a_conflict(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $expense = $this->alice->medicalExpenses()->where('paid_amount', 5000)->firstOrFail();
        $this->service()->attach($this->alice, $expense, $this->processed('png', 30, 30));

        $plan = $this->previewOf($bytes);

        $this->assertSame(1, $plan['counts']['receipts']['conflict']);
        $this->expectException(BackupException::class);
        $this->restoreOf($bytes);
    }

    public function test_request_id_clash_with_a_different_local_record_is_a_conflict(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $requestId = $this->alice->medicalExpenses()->whereNotNull('request_id')->value('request_id');
        $this->wipe($this->alice);
        $this->alice->medicalExpenses()->create(['status' => 'draft'])->forceFill(['request_id' => $requestId])->save();

        $plan = $this->previewOf($bytes);

        $this->assertSame(1, $plan['counts']['expenses']['conflict']);
    }

    public function test_in_flight_ocr_state_is_not_restored_as_processing(): void
    {
        $bytes = $this->forge($this->alice, ['data' => function (array $d) {
            $d['drafts'][0]['state'] = 'processing';

            return $d;
        }]);
        $this->wipe($this->alice);

        $this->restoreOf($bytes);

        $this->assertSame('pending', DB::table('receipt_drafts')->where('owner_id', $this->alice->id)->value('state'));
    }

    // ---- 所有者 ---------------------------------------------------------------------------------

    public function test_another_account_cannot_restore_the_backup_even_into_an_empty_account(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->bob);
        $bobFiles = $this->files();

        try {
            $this->restoreOf($bytes, $this->bob);
            $this->fail('別のアカウントに復元された');
        } catch (BackupException $e) {
            $this->assertStringContainsString('別のアカウント', $e->getMessage());
        }

        $this->assertSame(array_fill_keys(array_keys($this->rowCounts($this->bob)), 0), $this->rowCounts($this->bob));
        $this->assertSame($bobFiles, $this->files());
    }

    public function test_numeric_user_id_is_not_trusted(): void
    {
        // 数値の users.id が同じ別環境でも、安定識別子（Google subject）が違えば復元できない。
        $bytes = $this->backupBytes($this->alice);
        $this->alice->forceFill(['google_sub' => 'a-different-synthetic-subject'])->save();

        $this->expectException(BackupException::class);
        $this->previewOf($bytes);
    }

    public function test_same_subject_on_a_different_numeric_id_can_restore(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $this->alice->forceFill(['google_sub' => null])->save();
        $moved = \App\Models\User::create(['name' => '移行先', 'email' => 'moved@example.test']);
        $moved->forceFill(['google_sub' => 'synthetic-sub-alice'])->save();
        $this->assertNotSame($this->alice->id, $moved->id);

        $added = $this->restoreOf($bytes, $moved);

        $this->assertSame(4, $added['expenses']);
        $this->assertSame(4, DB::table('medical_expenses')->where('owner_id', $moved->id)->count());
        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
    }

    // ---- 申告済み ---------------------------------------------------------------------------------

    public function test_adding_into_a_filed_year_needs_explicit_confirmation(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $this->registerYear(2025, filed: true); // 現在のデータでは 2025 年が申告済み

        $plan = $this->previewOf($bytes);
        $this->assertSame([2025], $plan['filed_years']);

        try {
            $this->restoreOf($bytes);
            $this->fail('確認なしで申告済みの年度に追加された');
        } catch (BackupException $e) {
            $this->assertStringContainsString('申告済み', $e->getMessage());
        }
        $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());

        $this->restoreOf($bytes, confirmFiled: true);
        $this->assertSame(4, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
    }

    // ---- 失敗時の整合 -----------------------------------------------------------------------------

    public function test_database_failure_rolls_back_rows_and_collects_written_files(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $zero = $this->rowCounts($this->alice);
        $filesBefore = $this->files();

        Event::listen('eloquent.creating: '.Receipt::class, function (): void {
            throw new RuntimeException('synthetic-db-failure-with-secret-detail');
        });

        try {
            $this->restoreOf($bytes);
            $this->fail('失敗が握りつぶされた');
        } catch (BackupException $e) {
            $this->assertStringNotContainsString('synthetic-db-failure', $e->getMessage());
            $this->assertStringNotContainsString(self::PW, $e->getMessage());
        }

        $this->assertSame($zero, $this->rowCounts($this->alice), '途中まで書いた行が残らない');
        $this->assertSame($filesBefore, $this->files(), 'ロールバック後に画像ファイルを回収する');
        $this->assertSame(0, DB::table('receipt_deletions')->count(), '回収済みなので削除待ちも残らない');
        $this->assertNoTempLeft();
    }

    public function test_data_changed_after_preview_is_not_restored(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $path = $this->scratchFile($bytes);
        $plan = app(BackupRestorer::class)->preview($this->alice, $path, self::PW);

        $this->alice->calendarYears()->create(['year' => 2026]); // 確認後の変更（計画が変わる）
        $counts = $this->rowCounts($this->alice);

        try {
            app(BackupRestorer::class)->restore($this->alice, $path, self::PW, $plan['fingerprint'], false);
            $this->fail('確認後の変更を見逃した');
        } catch (BackupException $e) {
            $this->assertStringContainsString('変更されました', $e->getMessage());
        }

        $this->assertSame($counts, $this->rowCounts($this->alice));
        $this->assertSame([], $this->files());
    }

    public function test_wrong_password_at_restore_changes_nothing(): void
    {
        $bytes = $this->backupBytes($this->alice);
        $this->wipe($this->alice);
        $path = $this->scratchFile($bytes);
        $plan = app(BackupRestorer::class)->preview($this->alice, $path, self::PW);

        $this->expectException(BackupException::class);
        try {
            app(BackupRestorer::class)->restore($this->alice, $path, 'another-wrong-Password-1', $plan['fingerprint'], false);
        } finally {
            $this->assertSame(0, DB::table('medical_expenses')->where('owner_id', $this->alice->id)->count());
            $this->assertSame([], $this->files());
        }
    }
}
