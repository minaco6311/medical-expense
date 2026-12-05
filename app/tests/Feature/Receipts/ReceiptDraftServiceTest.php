<?php

namespace Tests\Feature\Receipts;

use App\Enums\DraftState;
use App\Models\MedicalExpense;
use App\Models\Receipt;
use App\Models\ReceiptDraft;
use App\Services\Receipts\Drafts\BatchTooLarge;
use App\Services\Receipts\Ocr\OcrEngine;
use App\Services\Receipts\ReceiptStorage;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/** 1 画像 1 下書き・再送・バッチ上限・個別エラー・OCR の状態遷移と回復（OCR コマンドはスクリプトに差し替え）。 */
class ReceiptDraftServiceTest extends DraftTestCase
{
    /** recognize() を差し替えた OcrEngine（OCR の最中に起きる出来事を再現する）。 */
    private function engine(Closure $callback): void
    {
        $this->app->instance(OcrEngine::class, new class(app(ReceiptStorage::class), $callback) extends OcrEngine
        {
            public function __construct(ReceiptStorage $storage, private readonly Closure $callback)
            {
                parent::__construct($storage);
            }

            public function recognize(Receipt $receipt): string
            {
                return ($this->callback)($receipt);
            }
        });
    }

    // ---- 1 画像 1 下書き・再送・上限・個別エラー ---------------------------------------------

    public function test_each_image_becomes_one_unconfirmed_draft_with_candidates(): void
    {
        $tmp = $this->fakeOcr();

        $results = $this->drafts()->registerBatch($this->alice, $this->operationId(), [$this->distinctPng(0), $this->distinctPng(1)]);

        $this->assertCount(2, $results);
        foreach ($results as $i => $result) {
            $this->assertSame($i, $result['ordinal']);
            $this->assertTrue($result['created']);
            $this->assertNull($result['error']);

            $this->assertSame(DraftState::Pending, $result['draft']->state);
            $draft = $this->drafts()->process($this->alice, $result['draft'])->load('medicalExpense.receipt');
            $this->assertSame(DraftState::Completed, $draft->state);
            $this->assertTrue($draft->isUnconfirmed());
            $this->assertSame($this->alice->id, $draft->owner_id);
            $this->assertSame($draft->medicalExpense->receipt->uuid, $draft->receipt_uuid, '候補は現在の画像のもの');
            $this->assertSame([3600], $draft->candidates['amount']);
            $this->assertSame(['2024-02-29'], $draft->candidates['date']);
        }
        $this->assertSame(2, MedicalExpense::query()->count());
        $this->assertSame(2, Receipt::query()->count());
        $this->assertSame([], $this->leftovers($tmp), 'OCR の一時ファイルは必ず削除される');
    }

    public function test_resending_the_same_operation_returns_the_same_drafts_and_adds_none(): void
    {
        $this->fakeOcr();
        $operation = $this->operationId();

        $first = $this->drafts()->registerBatch($this->alice, $operation, [$this->distinctPng(0), $this->distinctPng(1)]);
        $again = $this->drafts()->registerBatch($this->alice, $operation, [$this->distinctPng(0), $this->distinctPng(1)]);

        $this->assertSame([$first[0]['draft']->id, $first[1]['draft']->id], [$again[0]['draft']->id, $again[1]['draft']->id]);
        $this->assertFalse($again[0]['created']);
        $this->assertSame(2, ReceiptDraft::query()->count());
        $this->assertSame(2, MedicalExpense::query()->count());
        $this->assertSame(2, Receipt::query()->count());
        $this->assertCount(4, $this->files(), '再送で画像ファイルも増えない');

        $other = $this->drafts()->registerBatch($this->alice, $this->operationId(), [$this->distinctPng(0)]);
        $this->assertTrue($other[0]['created'], '別の操作は別の下書き');
        $this->assertSame(3, ReceiptDraft::query()->count());
    }

    public function test_resend_after_a_half_finished_registration_completes_without_duplicating_the_record(): void
    {
        $this->fakeOcr();
        $operation = $this->operationId();

        // 記録だけ作られて止まった状態（画像・下書き行なし）を再現する。
        $requestId = Uuid::uuid5($operation, 'receipt-draft:0')->toString();
        $this->alice->medicalExpenses()->make(['kind' => 'medical', 'status' => 'draft'])->forceFill(['request_id' => $requestId])->save();

        $result = $this->drafts()->registerBatch($this->alice, $operation, [$this->png()])[0];

        $this->assertNull($result['error']);
        $this->assertSame(1, MedicalExpense::query()->count());
        $this->assertSame(1, Receipt::query()->count());
        $this->assertSame(DraftState::Pending, $result['draft']->state);
        $this->assertSame(DraftState::Completed, $this->drafts()->process($this->alice, $result['draft'])->state);
    }

    public function test_over_the_batch_limit_registers_nothing(): void
    {
        $this->fakeOcr();
        config(['receipts.batch_max' => 2]);

        try {
            $this->drafts()->registerBatch($this->alice, $this->operationId(), [$this->distinctPng(0), $this->distinctPng(1), $this->distinctPng(2)]);
            $this->fail('上限超過は拒否される');
        } catch (BatchTooLarge $e) {
            $this->assertSame(2, $e->max);
            $this->assertStringContainsString('2枚まで', $e->getMessage());
        }

        $this->assertSame(0, MedicalExpense::query()->count());
        $this->assertSame([], $this->files());
    }

    public function test_an_invalid_image_fails_individually_and_the_others_still_register(): void
    {
        $this->fakeOcr();

        $results = $this->drafts()->registerBatch($this->alice, $this->operationId(), [
            $this->distinctPng(0),
            $this->upload($this->image('gif'), 'scan.gif'),
            $this->distinctPng(2),
        ]);

        $this->assertNull($results[0]['error']);
        $this->assertNull($results[2]['error']);
        $this->assertNull($results[1]['draft']);
        $this->assertStringContainsString('JPEG・PNG・WebP', $results[1]['error']);
        $this->assertSame(2, ReceiptDraft::query()->count());
        $this->assertSame(2, MedicalExpense::query()->count(), '失敗した画像の空の記録は残らない');
    }

    public function test_drafts_are_isolated_per_owner(): void
    {
        $this->fakeOcr();
        $operation = $this->operationId();

        $alice = $this->drafts()->registerBatch($this->alice, $operation, [$this->png()])[0]['draft'];
        $bob = $this->drafts()->registerBatch($this->bob, $operation, [$this->png()])[0]['draft'];

        $this->assertNotSame($alice->id, $bob->id, '同じ操作 UUID でも所有者が違えば別の下書き');
        $this->assertSame($this->bob->id, $bob->owner_id);
        $this->assertSame(1, ReceiptDraft::query()->ownedBy($this->alice)->count());
        $this->assertSame(1, ReceiptDraft::query()->ownedBy($this->bob)->count());
    }

    // ---- 失敗の区別（テスト用設定）--------------------------------------------------------------

    public function test_failure_timeout_and_unavailable_are_distinguished_and_cleaned_up(): void
    {
        $tmp = $this->fakeOcr('exit 3');
        $this->assertSame('failed', $this->oneDraft()->failure_code);
        $this->assertSame([], $this->leftovers($tmp));

        $tmp = $this->fakeOcr('exec sleep 5', ['tesseract_timeout' => 1]);
        $started = microtime(true);
        $timedOut = $this->oneDraft();
        $this->assertSame('timeout', $timedOut->failure_code);
        $this->assertLessThan(4, microtime(true) - $started, 'timeout で打ち切られる');
        $this->assertSame([], $this->leftovers($tmp));

        config(['receipts.ocr.tesseract' => $this->root.'/missing-binary']);
        $this->assertSame('unavailable', $this->oneDraft()->failure_code);

        $timedOut->load('medicalExpense.receipt');
        $this->assertSame(DraftState::Failed, $timedOut->state);
        $this->assertTrue($timedOut->isUnconfirmed(), '失敗しても下書きは残り、手入力で続けられる');
        $this->assertNotNull($timedOut->medicalExpense->receipt, '画像も残るので、見ながら手入力できる');
    }

    public function test_blank_and_unparsable_text_are_low_quality_failures(): void
    {
        $this->fakeOcr($this->printText(''));
        $blank = $this->oneDraft();
        $this->assertSame(DraftState::Failed, $blank->state);
        $this->assertSame('no_text', $blank->failure_code);
        $this->assertNull($blank->candidates);

        $this->fakeOcr($this->printText("~~ ## \n .."));
        $noise = $this->oneDraft();
        $this->assertSame('no_candidates', $noise->failure_code);
        $this->assertStringContainsString('見つけられません', $noise->failureMessage());
    }

    public function test_retry_after_a_failure_completes_with_candidates(): void
    {
        $this->fakeOcr('exit 3');
        $draft = $this->oneDraft();
        $this->assertSame(DraftState::Failed, $draft->state);

        $this->fakeOcr();
        $retried = $this->drafts()->retry($this->alice, $draft);

        $this->assertSame(DraftState::Completed, $retried->state);
        $this->assertNull($retried->failure_code);
        $this->assertSame([3600], $retried->candidates['amount']);
        $this->assertSame(1, Receipt::query()->count(), '再試行で画像は増えない');
    }

    public function test_ocr_never_logs_text_or_names(): void
    {
        $this->fakeOcr('exit 3');
        $logged = [];
        \Illuminate\Support\Facades\Log::listen(function ($event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context, JSON_UNESCAPED_UNICODE);
        });

        $this->oneDraft();
        $this->fakeOcr();
        $this->oneDraft();

        $all = implode("\n", $logged);
        foreach (['標本中央病院', 'テスト', '3600', 'receipt.png'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    // ---- processing の回復・競合 ---------------------------------------------------------------

    private function markProcessing(ReceiptDraft $draft, int $startedSecondsAgo, int $attempts = 1): void
    {
        DB::table('receipt_drafts')->where('id', $draft->id)->update([
            'state' => 'processing',
            'claim_token' => str_repeat('a', 32),
            'processing_started_at' => now()->subSeconds($startedSecondsAgo),
            'candidates' => null,
            'attempts' => $attempts,
        ]);
    }

    public function test_stale_processing_is_recovered_and_can_finish(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();
        config(['receipts.ocr.stale_after' => 300]);

        // 進行中（新しい）の作業には触らない。
        $this->markProcessing($draft, 10);
        $this->assertSame(0, $this->drafts()->recoverStale($this->alice));
        $this->assertSame(DraftState::Processing, $this->drafts()->process($this->alice, $draft)->state);

        // 止まったまま（古い）の作業は戻せる。
        $this->markProcessing($draft, 3600);
        $this->assertSame(1, $this->drafts()->recoverStale($this->alice));
        $this->assertSame(DraftState::Pending, $draft->refresh()->state);
        $this->assertSame(DraftState::Completed, $this->drafts()->process($this->alice, $draft)->state);
    }

    public function test_a_stale_claim_can_be_taken_over_directly_by_the_next_worker(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();

        $this->markProcessing($draft, 3600);
        $done = $this->drafts()->process($this->alice, $draft);

        $this->assertSame(DraftState::Completed, $done->state);
        $this->assertSame([3600], $done->candidates['amount']);
        $this->assertSame(2, $done->attempts);
    }

    public function test_repeatedly_stalled_work_ends_as_a_timeout_failure_instead_of_looping(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();

        $this->markProcessing($draft, 3600, attempts: 3);
        $this->assertSame(1, $this->drafts()->recoverStale($this->alice));

        $draft->refresh();
        $this->assertSame(DraftState::Failed, $draft->state);
        $this->assertSame('timeout', $draft->failure_code);

        // 手動の再試行は引き継ぎ回数を数え直して、もう一度試せる。
        $this->assertSame(DraftState::Completed, $this->drafts()->retry($this->alice, $draft)->state);
    }

    public function test_a_superseded_worker_does_not_overwrite_the_result(): void
    {
        [$draft] = $this->drafts()->registerOne($this->alice, $this->operationId(), 0, $this->png());

        // OCR の最中に、別の作業が引き継いだ（claim_token が変わった）状況。
        $this->engine(function (Receipt $receipt) use ($draft): string {
            DB::table('receipt_drafts')->where('id', $draft->id)->update(['claim_token' => str_repeat('b', 32)]);

            return self::SAMPLE_TEXT;
        });

        $result = $this->drafts()->process($this->alice, $draft);

        $this->assertSame(DraftState::Processing, $result->state, '引き継いだ側の作業が続く');
        $this->assertNull($result->candidates, '古い作業の結果は保存されない');
    }

    public function test_candidates_from_before_an_image_replacement_are_not_saved_to_the_latest_image(): void
    {
        [$draft] = $this->drafts()->registerOne($this->alice, $this->operationId(), 0, $this->png());
        $oldUuid = Receipt::query()->sole()->uuid;
        $newUuid = (string) Str::uuid();

        // OCR の最中に画像が差し替わった（receipts.uuid が変わった）。
        $this->engine(function (Receipt $receipt) use ($newUuid): string {
            Receipt::query()->whereKey($receipt->id)->update(['uuid' => $newUuid]);

            return self::SAMPLE_TEXT;
        });

        $stale = $this->drafts()->process($this->alice, $draft);

        $this->assertSame(DraftState::Pending, $stale->state, '差替え前の結果は捨てて、最新画像の読み取り待ちに戻す');
        $this->assertNull($stale->candidates);
        $this->assertNull($stale->receipt_uuid);
        $this->assertNotSame($oldUuid, Receipt::query()->sole()->uuid);

        // 最新画像の OCR 結果だけが保存される。
        $this->engine(fn (Receipt $receipt): string => "医療機関：最新病院\nお支払額：4000円");
        $fresh = $this->drafts()->process($this->alice, $draft);

        $this->assertSame(DraftState::Completed, $fresh->state);
        $this->assertSame($newUuid, $fresh->receipt_uuid);
        $this->assertSame([4000], $fresh->candidates['amount']);
    }

    // ---- 画像の差替え ---------------------------------------------------------------------------

    public function test_replacing_the_image_redoes_ocr_for_the_new_image_only(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();
        $before = Receipt::query()->sole();
        $oldKeys = [$before->storage_key, $before->preview_key];

        $this->fakeOcr($this->printText("医療機関：差替後病院\nお支払額：4000円"));
        $replaced = $this->drafts()->replaceImage($this->alice, $draft, $this->upload($this->image('png', 90, 45), 'new.png'));

        $after = Receipt::query()->sole();
        $this->assertNotSame($before->uuid, $after->uuid);
        $this->assertSame($after->uuid, $replaced->receipt_uuid);
        $this->assertSame(DraftState::Completed, $replaced->state);
        $this->assertSame([4000], $replaced->candidates['amount']);
        $this->assertSame(['差替後病院'], $replaced->candidates['provider']);
        foreach ($oldKeys as $key) {
            $this->assertFalse($this->disk()->exists($key), '差替え前の画像は削除される');
        }
        $this->assertCount(2, $this->files());
        $this->assertSame(1, ReceiptDraft::query()->count());
    }

    public function test_confirmed_records_cannot_be_retried_or_replaced(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();
        MedicalExpense::query()->whereKey($draft->medical_expense_id)->update(['status' => 'confirmed']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $this->drafts()->retry($this->alice, $draft);
    }
}
