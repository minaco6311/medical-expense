<?php

namespace Tests\Feature\Receipts;

use App\Models\MedicalExpense;
use App\Models\Receipt;
use App\Models\ReceiptDeletion;
use App\Services\Expenses\ConfirmationRequired;
use App\Services\Expenses\ExpenseRecorder;
use App\Services\Receipts\ReceiptPurger;
use App\Services\Receipts\ReceiptStorage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 保存・差替え・DB 失敗・削除待ちの再試行・復元・確定削除（本物の local ディスクと SQLite を使う）。 */
class ReceiptServiceTest extends ReceiptTestCase
{
    /** ファイルの代わりに同名のディレクトリを置き、ストレージからの削除を失敗させる。 */
    private function blockDeletion(string $key): void
    {
        unlink($this->root.'/'.$key);
        mkdir($this->root.'/'.$key);
    }

    private function unblockDeletion(string $key): void
    {
        rmdir($this->root.'/'.$key);
    }

    private function failDatabase(string $event): void
    {
        DB::unprepared("CREATE TRIGGER fail_receipt BEFORE {$event} ON receipts BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
    }

    private function recoverDatabase(): void
    {
        DB::unprepared('DROP TRIGGER fail_receipt');
    }

    // ---- 保存 --------------------------------------------------------------------------------

    public function test_attach_stores_both_files_privately_with_random_server_keys(): void
    {
        $expense = $this->createExpense();
        $processed = $this->processed('jpeg');

        $receipt = $this->service()->attach($this->alice, $expense, $processed);
        $row = Receipt::query()->sole();

        $this->assertSame($receipt->id, $row->id);
        $this->assertSame($this->alice->id, $row->owner_id);
        $this->assertSame($expense->id, $row->medical_expense_id);
        $this->assertTrue(Str::isUuid($row->uuid));
        $this->assertSame('image/jpeg', $row->mime);
        $this->assertSame($processed->size(), $row->size);
        $this->assertSame($processed->hash(), $row->hash);
        $this->assertSame([80, 40], [$row->width, $row->height]);

        $this->assertMatchesRegularExpression('#^receipts/'.$this->alice->id.'/[0-9a-f]{40}\.jpg$#', $row->storage_key);
        $this->assertMatchesRegularExpression('#^receipts/'.$this->alice->id.'/[0-9a-f]{40}-preview\.jpg$#', $row->preview_key);

        $this->assertSame($processed->fullBytes, $this->disk()->get($row->storage_key));
        $this->assertSame($processed->previewBytes, $this->disk()->get($row->preview_key));
        $this->assertSame('private', $this->disk()->getVisibility($row->storage_key));
        $this->assertCount(2, $this->files());
        $this->assertFileExists($this->root.'/'.$row->storage_key, '一時フォルダの中に実際に書かれている');
        $this->assertSame(0, ReceiptDeletion::query()->count());
    }

    public function test_keys_differ_per_image_and_ignore_the_client_file_name(): void
    {
        $first = $this->service()->attachUpload($this->alice, $this->createExpense(), $this->upload($this->image('png'), '../../etc/passwd.php'));
        $second = $this->service()->attachUpload($this->alice, $this->createExpense(), $this->upload($this->image('png'), '../../etc/passwd.php'));

        $this->assertNotSame($first->storage_key, $second->storage_key);
        $this->assertStringNotContainsString('passwd', $first->storage_key.$first->preview_key);
        $this->assertStringEndsWith('.png', $first->storage_key);
        $this->assertCount(4, $this->files());
    }

    public function test_every_format_can_be_stored_and_keeps_its_own_mime(): void
    {
        foreach (['jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'] as $format => $mime) {
            $receipt = $this->attached(null, null, $format);
            $this->assertSame($mime, $receipt->mime);
            $this->assertStringEndsWith('.'.($format === 'jpeg' ? 'jpg' : $format), $receipt->storage_key);
        }
    }

    public function test_invalid_upload_writes_nothing(): void
    {
        $expense = $this->createExpense();

        try {
            $this->service()->attachUpload($this->alice, $expense, $this->upload($this->image('gif'), 'a.jpg'));
            $this->fail('GIF は受け付けない');
        } catch (\App\Services\Receipts\InvalidReceiptImage) {
            $this->assertSame([], $this->files());
            $this->assertSame(0, Receipt::query()->count());
        }
    }

    public function test_other_owner_cannot_attach_and_nothing_is_written(): void
    {
        $expense = $this->createExpense();

        try {
            $this->service()->attach($this->bob, $expense, $this->processed());
            $this->fail('他の所有者の記録には付けられない');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        $this->assertSame([], $this->files());
        $this->assertSame(0, Receipt::query()->count());
    }

    public function test_trashed_expense_cannot_receive_an_image_and_the_new_file_is_collected(): void
    {
        $expense = $this->createExpense();
        $expense->delete();

        try {
            $this->service()->attach($this->alice, $expense, $this->processed());
            $this->fail('ゴミ箱の記録には付けられない');
        } catch (ModelNotFoundException) {
            $this->assertSame([], $this->files(), '先に書いた新画像は回収される');
            $this->assertSame(0, ReceiptDeletion::query()->count());
        }
    }

    public function test_filed_year_requires_confirmation_and_collects_the_new_file(): void
    {
        $this->registerYear(2026, filed: true);
        $expense = $this->createExpense();

        try {
            $this->service()->attach($this->alice, $expense, $this->processed());
            $this->fail('申告済み年度は確認が必要');
        } catch (ConfirmationRequired $e) {
            $this->assertArrayHasKey('filed_year', $e->messages);
            $this->assertSame([], $this->files());
        }

        $this->service()->attach($this->alice, $expense, $this->processed(), ['filed_year']);
        $this->assertSame(1, Receipt::query()->count());
    }

    // ---- 差替え ------------------------------------------------------------------------------

    public function test_replace_switches_the_reference_then_removes_old_files(): void
    {
        $expense = $this->createExpense();
        $old = $this->service()->attach($this->alice, $expense, $this->processed('jpeg', 80, 40));
        $oldKeys = [$old->storage_key, $old->preview_key];

        $new = $this->service()->attach($this->alice, $expense, $this->processed('png', 90, 50));

        $this->assertSame(1, Receipt::query()->count(), '記録ごとに 1 画像');
        $row = Receipt::query()->sole();
        $this->assertSame($old->id, $row->id);
        $this->assertSame('image/png', $row->mime);
        $this->assertSame([90, 50], [$row->width, $row->height]);
        $this->assertNotSame($old->uuid, $row->uuid);
        $this->assertSame([$new->storage_key, $new->preview_key], [$row->storage_key, $row->preview_key]);

        foreach ($oldKeys as $key) {
            $this->assertFalse($this->disk()->exists($key), '古い画像は DB 確定後に削除される');
        }
        $this->assertCount(2, $this->files());
        $this->assertSame(0, ReceiptDeletion::query()->count());
    }

    public function test_replace_db_failure_keeps_old_image_and_collects_new_files(): void
    {
        $expense = $this->createExpense();
        $old = $this->service()->attach($this->alice, $expense, $this->processed('jpeg', 80, 40));
        $filesBefore = $this->files();

        $this->failDatabase('UPDATE');
        try {
            $this->service()->attach($this->alice, $expense, $this->processed('png', 90, 50));
            $this->fail('DB の失敗は呼び出し元に伝わる');
        } catch (QueryException) {
            // 期待どおり
        }
        $this->recoverDatabase();

        $row = Receipt::query()->sole();
        $this->assertSame([$old->storage_key, $old->preview_key, $old->hash], [$row->storage_key, $row->preview_key, $row->hash], '参照は変わらない');
        $this->assertEqualsCanonicalizing($filesBefore, $this->files(), '新しく書いたファイルは回収され、古いファイルは残る');
        $this->assertSame(0, ReceiptDeletion::query()->count(), '削除待ちも巻き戻る');
    }

    public function test_first_upload_db_failure_leaves_no_files(): void
    {
        $expense = $this->createExpense();

        $this->failDatabase('INSERT');
        try {
            $this->service()->attach($this->alice, $expense, $this->processed());
            $this->fail('DB の失敗は呼び出し元に伝わる');
        } catch (QueryException) {
            // 期待どおり
        }
        $this->recoverDatabase();

        $this->assertSame([], $this->files());
        $this->assertSame(0, Receipt::query()->count());
    }

    public function test_orphan_that_cannot_be_deleted_becomes_a_durable_pending_row(): void
    {
        $key = 'receipts/'.$this->alice->id.'/'.bin2hex(random_bytes(20)).'.jpg';
        $this->disk()->put($key, 'synthetic');
        $this->blockDeletion($key);

        app(ReceiptPurger::class)->discardOrphans($this->alice->id, [$key]);

        $row = ReceiptDeletion::query()->sole();
        $this->assertSame([$this->alice->id, $key, 1], [$row->owner_id, $row->storage_key, $row->attempts]);
        $this->assertNotNull($row->last_error);
    }

    public function test_failed_old_file_deletion_stays_pending_and_the_command_retries_it(): void
    {
        $expense = $this->createExpense();
        $old = $this->service()->attach($this->alice, $expense, $this->processed('jpeg', 80, 40));
        $this->blockDeletion($old->storage_key);

        // 古いファイルを消せなくても、差替え自体は成功する。
        $new = $this->service()->attach($this->alice, $expense, $this->processed('png', 90, 50));

        $this->assertSame($new->storage_key, Receipt::query()->sole()->storage_key);
        $this->assertFalse($this->disk()->exists($old->preview_key), '消せた方は消えている');
        $pending = ReceiptDeletion::query()->sole();
        $this->assertSame($old->storage_key, $pending->storage_key);
        $this->assertSame([$this->alice->id, 1], [$pending->owner_id, $pending->attempts]);
        $this->assertNotNull($pending->last_error);
        $this->assertNotNull($pending->last_attempted_at);

        $this->artisan('receipts:purge-pending')->assertExitCode(1);
        $this->assertSame(2, $pending->fresh()->attempts);

        $this->unblockDeletion($old->storage_key);
        $this->artisan('receipts:purge-pending')->assertExitCode(0);

        $this->assertSame(0, ReceiptDeletion::query()->count());
        $this->assertCount(2, $this->files(), '現在の画像の 2 ファイルだけが残る');
    }

    public function test_purge_command_with_nothing_pending_succeeds(): void
    {
        $this->artisan('receipts:purge-pending', ['--limit' => 5])->assertExitCode(0);
    }

    // ---- 削除待ちの安全確認 ------------------------------------------------------------------

    public function test_purge_never_deletes_a_path_owned_by_someone_else(): void
    {
        $bobKey = 'receipts/'.$this->bob->id.'/'.bin2hex(random_bytes(20)).'.jpg';
        $this->disk()->put($bobKey, 'bob-synthetic');

        // 甲の削除待ちとして乙のファイルを指していても消さない。
        ReceiptDeletion::schedule($this->alice->id, $bobKey);

        $sentinelName = basename($this->root).'-sentinel.txt';
        $sentinel = dirname($this->root).'/'.$sentinelName;
        file_put_contents($sentinel, 'outside');
        ReceiptDeletion::schedule($this->alice->id, '../'.$sentinelName);
        ReceiptDeletion::schedule($this->alice->id, 'receipts/'.$this->alice->id.'/../'.$this->bob->id.'/x.jpg');

        try {
            $result = app(ReceiptPurger::class)->purgePending();

            $this->assertSame(['deleted' => 0, 'failed' => 3], $result);
            $this->assertTrue($this->disk()->exists($bobKey));
            $this->assertFileExists($sentinel);
            $this->assertSame(3, ReceiptDeletion::query()->count());
            $this->assertSame(3, ReceiptDeletion::query()->where('attempts', 1)->count());
        } finally {
            @unlink($sentinel);
        }
    }

    public function test_purge_never_deletes_a_file_that_a_receipt_still_uses(): void
    {
        $receipt = $this->attached();
        ReceiptDeletion::schedule($this->alice->id, $receipt->storage_key);

        $result = app(ReceiptPurger::class)->purgePending();

        $this->assertSame(['deleted' => 1, 'failed' => 0], $result);
        $this->assertTrue($this->disk()->exists($receipt->storage_key), '使用中のファイルは残る');
        $this->assertSame(0, ReceiptDeletion::query()->count(), '待ちだけが取り消される');
    }

    public function test_key_ownership_check(): void
    {
        $hex = str_repeat('a', 40);

        $this->assertTrue(ReceiptStorage::keyBelongsTo("receipts/7/$hex.jpg", 7));
        $this->assertTrue(ReceiptStorage::keyBelongsTo("receipts/7/$hex-preview.jpg", 7));
        $this->assertFalse(ReceiptStorage::keyBelongsTo("receipts/7/$hex.jpg", 8));
        $this->assertFalse(ReceiptStorage::keyBelongsTo("receipts/17/$hex.jpg", 7));
        $this->assertFalse(ReceiptStorage::keyBelongsTo("receipts/7/$hex.php", 7));
        $this->assertFalse(ReceiptStorage::keyBelongsTo("receipts/7/../8/$hex.jpg", 7));
        $this->assertFalse(ReceiptStorage::keyBelongsTo("other/7/$hex.jpg", 7));
        $this->assertFalse(ReceiptStorage::keyBelongsTo("receipts/7/$hex.jpg\n", 7));
    }

    // ---- ゴミ箱・復元・確定削除 --------------------------------------------------------------

    public function test_trash_and_restore_keep_the_image(): void
    {
        $expense = $this->createExpense();
        $receipt = $this->service()->attach($this->alice, $expense, $this->processed());
        $recorder = new ExpenseRecorder;

        $recorder->trash($this->alice, $expense);
        $this->assertTrue($this->disk()->exists($receipt->storage_key), 'ゴミ箱でも画像は残る');
        $this->assertSame(1, Receipt::query()->count());

        $recorder->restore($this->alice, $expense);

        $this->assertNull(MedicalExpense::query()->findOrFail($expense->id)->deleted_at);
        $this->assertSame($receipt->storage_key, Receipt::query()->sole()->storage_key);
        $this->assertTrue($this->disk()->exists($receipt->storage_key));
        $this->assertTrue($this->disk()->exists($receipt->preview_key));
        $this->assertSame(0, ReceiptDeletion::query()->count());
    }

    public function test_force_delete_removes_image_files_after_the_database_commit(): void
    {
        $expense = $this->createExpense();
        $this->service()->attach($this->alice, $expense, $this->processed());
        $other = $this->attached(null, $this->bob);
        $recorder = new ExpenseRecorder;
        $recorder->trash($this->alice, $expense);

        try {
            $recorder->forceDelete($this->alice, $expense);
            $this->fail('確認が必要');
        } catch (ConfirmationRequired) {
            $this->assertCount(4, $this->files(), '確認前は何も消えない');
        }

        $recorder->forceDelete($this->alice, $expense, ['force_delete']);

        $this->assertSame(0, MedicalExpense::withTrashed()->ownedBy($this->alice)->count());
        $this->assertEqualsCanonicalizing(
            [$other->storage_key, $other->preview_key],
            $this->files(),
            '他の所有者の画像は残る',
        );
        $this->assertCount(2, $this->files());
        $this->assertSame(1, Receipt::query()->count());
        $this->assertSame(0, ReceiptDeletion::query()->count());
    }

    public function test_force_delete_does_not_purge_files_on_outer_rollback(): void
    {
        $expense = $this->createExpense();
        $receipt = $this->attached($expense);
        $recorder = new ExpenseRecorder;
        $recorder->trash($this->alice, $expense);

        DB::beginTransaction();
        try {
            $recorder->forceDelete($this->alice, $expense, ['force_delete']);
            $this->assertTrue($this->disk()->exists($receipt->storage_key));
        } finally {
            DB::rollBack();
        }

        $this->assertDatabaseHas('receipts', ['id' => $receipt->id]);
        $this->assertTrue($this->disk()->exists($receipt->storage_key));
        $this->assertTrue($this->disk()->exists($receipt->preview_key));
        $this->assertDatabaseCount('receipt_deletions', 0);
    }

    public function test_force_delete_with_undeletable_file_keeps_a_pending_row_for_retry(): void
    {
        $expense = $this->createExpense();
        $receipt = $this->service()->attach($this->alice, $expense, $this->processed());
        $recorder = new ExpenseRecorder;
        $recorder->trash($this->alice, $expense);
        $this->blockDeletion($receipt->storage_key);

        $recorder->forceDelete($this->alice, $expense, ['force_delete']);

        $this->assertSame(0, MedicalExpense::withTrashed()->count(), '記録は削除済み');
        $this->assertSame(0, Receipt::query()->count());
        $this->assertSame([$receipt->storage_key], ReceiptDeletion::query()->pluck('storage_key')->all());
        $this->assertFalse($this->disk()->exists($receipt->preview_key));

        $this->unblockDeletion($receipt->storage_key);
        $this->artisan('receipts:purge-pending')->assertExitCode(0);

        $this->assertSame([], $this->files());
        $this->assertSame(0, ReceiptDeletion::query()->count());
    }

    public function test_force_delete_db_failure_keeps_record_and_files(): void
    {
        $expense = $this->createExpense();
        $this->service()->attach($this->alice, $expense, $this->processed());
        $recorder = new ExpenseRecorder;
        $recorder->trash($this->alice, $expense);

        $this->failDatabase('DELETE');
        try {
            $recorder->forceDelete($this->alice, $expense, ['force_delete']);
            $this->fail('DB の失敗は伝わる');
        } catch (QueryException) {
            // 期待どおり
        }
        $this->recoverDatabase();

        $this->assertSame(1, MedicalExpense::onlyTrashed()->count());
        $this->assertSame(1, Receipt::query()->count());
        $this->assertCount(2, $this->files(), 'DB が確定しなかったので画像は消さない');
        $this->assertSame(0, ReceiptDeletion::query()->count());
    }

    // ---- DB 制約 -----------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function rawReceipt(int $ownerId, int $expenseId, array $overrides = []): array
    {
        $hex = bin2hex(random_bytes(20));

        return array_merge([
            'owner_id' => $ownerId,
            'medical_expense_id' => $expenseId,
            'uuid' => (string) Str::uuid(),
            'mime' => 'image/jpeg',
            'size' => 10,
            'width' => 1,
            'height' => 1,
            'hash' => str_repeat('0', 64),
            'storage_key' => "receipts/$ownerId/$hex.jpg",
            'preview_key' => "receipts/$ownerId/$hex-preview.jpg",
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ], $overrides);
    }

    public function test_composite_foreign_key_rejects_another_owners_expense(): void
    {
        $aliceExpense = $this->createExpense();

        DB::table('receipts')->insert($this->rawReceipt($this->alice->id, $aliceExpense->id));
        $this->assertSame(1, DB::table('receipts')->count());

        try {
            DB::table('receipts')->insert($this->rawReceipt($this->bob->id, $aliceExpense->id));
            $this->fail('他の所有者の記録には付けられない');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('receipts')->count());
        }
    }

    public function test_only_one_receipt_per_expense(): void
    {
        $expense = $this->createExpense();
        DB::table('receipts')->insert($this->rawReceipt($this->alice->id, $expense->id));

        $this->expectException(QueryException::class);
        DB::table('receipts')->insert($this->rawReceipt($this->alice->id, $expense->id));
    }

    public function test_receipt_attributes_are_not_mass_assignable_and_owner_is_immutable(): void
    {
        $receipt = $this->attached();

        try {
            $receipt->forceFill(['owner_id' => $this->bob->id])->save();
            $this->fail('owner_id は変更できない');
        } catch (\LogicException) {
            $this->assertSame($this->alice->id, $receipt->fresh()->owner_id);
        }

        $this->expectException(\Illuminate\Database\Eloquent\MassAssignmentException::class);
        Receipt::create(['storage_key' => 'receipts/1/x.jpg']);
    }

    public function test_service_never_builds_external_urls_or_trusts_client_metadata(): void
    {
        $files = array_merge(
            glob(app_path('Services/Receipts/*.php')) ?: [],
            [app_path('Http/Controllers/Expenses/ReceiptController.php')],
        );
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            // 署名付き URL は認可・所有者確認後に ReceiptStorage の 1 か所だけで発行する。
            $this->assertSame(basename($file) === 'ReceiptStorage.php' ? 1 : 0, substr_count($source, '->temporaryUrl('), basename($file).' の temporaryUrl');
            foreach (['->url(', 'Storage::url', 'getClientOriginalName', 'getClientMimeType', 'getClientOriginalExtension', '->getMimeType('] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $source, basename($file).' が '.$forbidden.' を使っている');
            }
        }
    }
}
