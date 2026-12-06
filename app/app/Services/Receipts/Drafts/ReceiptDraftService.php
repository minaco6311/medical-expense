<?php

namespace App\Services\Receipts\Drafts;

use App\Enums\DraftState;
use App\Enums\MedicalProviderType;
use App\Models\FamilyMember;
use App\Models\MedicalExpense;
use App\Models\MedicalProvider;
use App\Models\Receipt;
use App\Models\ReceiptDraft;
use App\Models\User;
use App\Services\Expenses\ExpenseRecorder;
use App\Services\Receipts\InvalidReceiptImage;
use App\Services\Receipts\Ocr\OcrEngine;
use App\Services\Receipts\Ocr\OcrFailed;
use App\Services\Receipts\Ocr\ReceiptTextParser;
use App\Services\Receipts\ReceiptImageProcessor;
use App\Services\Receipts\ReceiptService;
use App\Services\Receipts\ReceiptStorageFailure;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * 領収書画像 → 下書き（1 画像 1 下書き）と OCR の作業管理。
 *
 * 書き込みは工程 4・5 の入口を再利用する: 下書きの記録は ExpenseRecorder::create（request_id で再送を吸収）、
 * 画像は ReceiptService::attach / ReceiptStorage。OCR の状態と候補だけをこのサービスが receipt_drafts に持つ。
 *
 * 再送の扱い: 同じ（操作 UUID, 画像の序数）は常に同じ下書きになり、増えない。記録の request_id も
 * 操作 UUID と序数から決まる値なので、途中で止まった後の再送でも記録は 1 件のまま。
 *
 * processing の回復（同期ワーカーでも動く、キュー不要の方式）:
 *  - claim は所有者ロック付きトランザクションで行い、claim_token と開始時刻を残す。
 *  - OCR は DB ロックの外で実行し、結果の保存時に「token が自分のもの」「画像の uuid が claim 時と同じ」を再確認する。
 *    差し替えや回復で持ち主が変わっていれば、結果は捨てる（最新画像にだけ候補が付く）。
 *  - 例外・タイムアウトは failed + 理由コードで終わる。プロセスごと落ちて processing のまま残った行は、
 *    stale_after を過ぎると recoverStale() か次の claim で pending（上限回数を超えたら failed/timeout）へ戻る。
 */
final class ReceiptDraftService
{
    public function __construct(
        private readonly ExpenseRecorder $recorder,
        private readonly ReceiptService $receipts,
        private readonly ReceiptImageProcessor $processor,
        private readonly OcrEngine $ocr,
        private readonly ReceiptTextParser $parser,
    ) {}

    public function batchMax(): int
    {
        return max(1, (int) config('receipts.batch_max'));
    }

    /**
     * 複数画像をまとめて下書きにする。OCR は画像ごとの別リクエストで実行する。
     *
     * @param  list<mixed>  $files  序数 = 配列の位置（送信時の並びが変わらない限り再送で同じ下書きに戻る）
     * @return list<array{ordinal: int, draft: ReceiptDraft|null, created: bool, error: string|null}>
     *
     * @throws BatchTooLarge
     */
    public function registerBatch(User $owner, string $operationId, array $files): array
    {
        $files = array_values($files);
        if (count($files) > $this->batchMax()) {
            throw new BatchTooLarge($this->batchMax());
        }

        $operationId = strtolower($operationId);
        $results = [];

        foreach ($files as $ordinal => $file) {
            try {
                if (! $file instanceof UploadedFile) {
                    throw new InvalidReceiptImage('画像を受け取れませんでした。もう一度お試しください。');
                }

                [$draft, $created] = $this->registerOne($owner, $operationId, $ordinal, $file);
                $results[] = ['ordinal' => $ordinal, 'draft' => $draft, 'created' => $created, 'error' => null];
            } catch (InvalidReceiptImage|ReceiptStorageFailure $e) {
                $results[] = ['ordinal' => $ordinal, 'draft' => null, 'created' => false, 'error' => $e->getMessage()];
            } catch (Throwable) {
                Log::warning('Receipt draft registration failed.');
                $results[] = ['ordinal' => $ordinal, 'draft' => null, 'created' => false, 'error' => '登録できませんでした。もう一度お試しください。'];
            }
        }

        return $results;
    }

    /**
     * 1 画像ぶんの下書き（記録・画像・OCR 状態）を作る。OCR はまだ行わない。
     *
     * @return array{0: ReceiptDraft, 1: bool} [下書き, 新規に作ったか]
     *
     * @throws InvalidReceiptImage
     */
    public function registerOne(User $owner, string $operationId, int $ordinal, UploadedFile $file): array
    {
        $existing = $this->findByOperation($owner, $operationId, $ordinal);
        if ($existing !== null) {
            return [$existing, false];
        }

        $image = $this->processor->processUpload($file);

        $requestId = Uuid::uuid5($operationId, 'receipt-draft:'.$ordinal)->toString();
        [$expense, $created] = $this->recorder->create($owner, ['kind' => 'medical', 'status' => 'draft'], $requestId);

        try {
            if ($this->receipts->find($owner, $expense) === null) {
                $this->receipts->attach($owner, $expense, $image);
            }
        } catch (Throwable $e) {
            if ($created) {
                $this->discardEmpty($owner, $expense);
            }

            throw $e;
        }

        try {
            $draft = new ReceiptDraft;
            $draft->forceFill([
                'owner_id' => $owner->getKey(),
                'medical_expense_id' => $expense->getKey(),
                'operation_id' => $operationId,
                'ordinal' => $ordinal,
                'state' => DraftState::Pending->value,
            ])->save();
        } catch (QueryException $e) {
            // 同時の再送が先に作った場合は、それを使う。
            $draft = $this->findByOperation($owner, $operationId, $ordinal) ?? throw $e;

            return [$draft, false];
        }

        return [$draft, true];
    }

    /**
     * 画像を差し替えて、新しい画像で OCR をやり直す。差替え前の画像の OCR 結果は保存されない。
     *
     * @param  list<string>  $confirmed  確認済みのキー（filed_year）
     *
     * @throws InvalidReceiptImage
     * @throws \App\Services\Expenses\ConfirmationRequired
     */
    public function replaceImage(User $owner, ReceiptDraft $draft, UploadedFile $file, array $confirmed = []): ReceiptDraft
    {
        $image = $this->processor->processUpload($file);
        $expense = $this->unconfirmedExpense($owner, $draft);

        $this->receipts->attach($owner, $expense, $image, $confirmed);

        DB::transaction(function () use ($owner, $draft): void {
            $this->recorder->lockOwner($owner);
            $fresh = ReceiptDraft::query()->ownedBy($owner)->lockForUpdate()->findOrFail($draft->getKey());
            $fresh->forceFill([
                'state' => DraftState::Pending->value,
                'receipt_uuid' => null,
                'candidates' => null,
                'failure_code' => null,
                'attempts' => 0,
                'claim_token' => null,
                'processing_started_at' => null,
                'processed_at' => null,
            ])->save();
        });

        return $this->process($owner, $draft->refresh());
    }

    /** OCR をやり直す（失敗後・完了後どちらからでも）。processing 中（回復前）の作業には割り込まない。 */
    public function retry(User $owner, ReceiptDraft $draft): ReceiptDraft
    {
        $this->unconfirmedExpense($owner, $draft);

        return $this->process($owner, $draft, force: true);
    }

    /**
     * 作業待ち（pending・回復済みの stale）や force 指定の下書きの OCR を同期で実行する。
     * 他の作業が processing 中・すでに完了・確定済みのときは何もせず現在の状態を返す。
     */
    public function process(User $owner, ReceiptDraft $draft, bool $force = false): ReceiptDraft
    {
        $claim = $this->claim($owner, $draft, $force);
        if ($claim === null) {
            return $draft->refresh();
        }

        [$token, $receiptUuid, $receipt] = $claim;

        $candidates = null;
        $failure = null;
        try {
            $text = $this->ocr->recognize($receipt);
            if (trim($text) === '') {
                $failure = 'no_text';
            } else {
                $candidates = $this->parser->parse($text, $this->knownNames($owner));
                if (ReceiptTextParser::isEmpty($candidates)) {
                    $failure = 'no_candidates';
                    $candidates = null;
                }
            }
            unset($text);
        } catch (OcrFailed $e) {
            $failure = $e->reason;
        } catch (Throwable) {
            Log::warning('Receipt OCR crashed.');
            $failure = 'failed';
        }

        return $this->finish($owner, $draft, $token, $receiptUuid, $candidates, $failure);
    }

    /**
     * stale_after を過ぎても processing のままの下書きを戻す（所有者ごと）。
     *
     * @return int 戻した件数
     */
    public function recoverStale(User $owner): int
    {
        return DB::transaction(function () use ($owner): int {
            $this->recorder->lockOwner($owner);

            $rows = ReceiptDraft::query()->ownedBy($owner)
                ->where('state', DraftState::Processing->value)
                ->where('processing_started_at', '<', $this->staleBefore())
                ->lockForUpdate()->get();

            foreach ($rows as $row) {
                $this->release($row);
            }

            return $rows->count();
        });
    }

    // ---- 内部 -----------------------------------------------------------------------------

    /** @return array{0: string, 1: string, 2: Receipt}|null */
    private function claim(User $owner, ReceiptDraft $draft, bool $force): ?array
    {
        return DB::transaction(function () use ($owner, $draft, $force): ?array {
            $this->recorder->lockOwner($owner);

            $fresh = ReceiptDraft::query()->ownedBy($owner)->lockForUpdate()->findOrFail($draft->getKey());
            $expense = MedicalExpense::query()->ownedBy($owner)->find($fresh->medical_expense_id);
            if ($expense === null || ! $expense->isDraft()) {
                return null;
            }

            if ($fresh->state === DraftState::Processing) {
                if ($fresh->processing_started_at !== null && $fresh->processing_started_at->gte($this->staleBefore())) {
                    return null; // 他の作業が進行中
                }
                $this->release($fresh);
                if ($fresh->state === DraftState::Failed) {
                    return null; // 引き継ぎの上限を超えた
                }
            }

            if ($fresh->state === DraftState::Completed && ! $force) {
                return null;
            }

            $receipt = Receipt::query()->where('owner_id', $owner->getKey())->where('medical_expense_id', $expense->getKey())->first();
            if ($receipt === null) {
                if ($fresh->state !== DraftState::Completed || $fresh->receipt_uuid !== null) {
                    $this->fail($fresh, 'no_image');
                }

                return null;
            }

            $token = bin2hex(random_bytes(16));
            $fresh->forceFill([
                'state' => DraftState::Processing->value,
                'receipt_uuid' => $receipt->uuid,
                'candidates' => null,
                'failure_code' => null,
                'attempts' => $force ? 1 : $fresh->attempts + 1,
                'claim_token' => $token,
                'processing_started_at' => now(),
            ])->save();

            return [$token, $receipt->uuid, $receipt];
        });
    }

    /** @param array<string, mixed>|null $candidates */
    private function finish(User $owner, ReceiptDraft $draft, string $token, string $receiptUuid, ?array $candidates, ?string $failure): ReceiptDraft
    {
        return DB::transaction(function () use ($owner, $draft, $token, $receiptUuid, $candidates, $failure): ReceiptDraft {
            $this->recorder->lockOwner($owner);

            $fresh = ReceiptDraft::query()->ownedBy($owner)->lockForUpdate()->findOrFail($draft->getKey());

            // 回復・差替え・再試行で持ち主が変わっていたら、この結果は捨てる。
            if ($fresh->state !== DraftState::Processing || $fresh->claim_token !== $token) {
                return $fresh;
            }

            // 画像が差し替わっていたら（uuid が変わっていたら）、差替え前の画像の結果は最新画像に付けない。
            $currentUuid = Receipt::query()->where('owner_id', $owner->getKey())
                ->where('medical_expense_id', $fresh->medical_expense_id)->value('uuid');
            if ($currentUuid !== $receiptUuid) {
                $fresh->forceFill([
                    'state' => DraftState::Pending->value,
                    'receipt_uuid' => null,
                    'candidates' => null,
                    'claim_token' => null,
                    'processing_started_at' => null,
                ])->save();

                return $fresh;
            }

            if ($failure !== null) {
                $this->fail($fresh, $failure);
            } else {
                $fresh->forceFill([
                    'state' => DraftState::Completed->value,
                    'candidates' => $candidates,
                    'failure_code' => null,
                    'claim_token' => null,
                    'processing_started_at' => null,
                    'processed_at' => now(),
                ])->save();
            }

            return $fresh;
        });
    }

    /** processing のまま止まった行を戻す。上限回数を超えていたら failed(timeout)。 */
    private function release(ReceiptDraft $row): void
    {
        if ($row->attempts >= max(1, (int) config('receipts.ocr.max_attempts'))) {
            $this->fail($row, 'timeout');

            return;
        }

        $row->forceFill([
            'state' => DraftState::Pending->value,
            'claim_token' => null,
            'processing_started_at' => null,
        ])->save();
    }

    private function fail(ReceiptDraft $row, string $code): void
    {
        $row->forceFill([
            'state' => DraftState::Failed->value,
            'candidates' => null,
            'failure_code' => $code,
            'claim_token' => null,
            'processing_started_at' => null,
            'processed_at' => now(),
        ])->save();
    }

    private function staleBefore(): Carbon
    {
        return now()->subSeconds(max(1, (int) config('receipts.ocr.stale_after')));
    }

    private function findByOperation(User $owner, string $operationId, int $ordinal): ?ReceiptDraft
    {
        return ReceiptDraft::query()->ownedBy($owner)
            ->where('operation_id', $operationId)->where('ordinal', $ordinal)->first();
    }

    private function unconfirmedExpense(User $owner, ReceiptDraft $draft): MedicalExpense
    {
        $expense = MedicalExpense::query()->ownedBy($owner)->whereKey($draft->medical_expense_id)->firstOrFail();
        abort_unless($draft->isOwnedBy($owner) && $expense->isDraft(), 404);

        return $expense;
    }

    /** 画像の保存に失敗したとき、作ったばかりの空の下書き記録を残さない。 */
    private function discardEmpty(User $owner, MedicalExpense $expense): void
    {
        try {
            $this->recorder->trash($owner, $expense);
            $this->recorder->forceDelete($owner, $expense, ['force_delete']);
        } catch (Throwable) {
            Log::warning('Empty receipt draft could not be discarded.');
        }
    }

    /** 他の下書きと衝突しない操作 UUID（画面の初期値）。 */
    public static function newOperationId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * OCR 本文と照合する、所有者の登録済み名称（アーカイブ済み・交通機関を除く）。
     *
     * @return array{providers: list<string>, patients: list<string>}
     */
    private function knownNames(User $owner): array
    {
        $providers = MedicalProvider::query()->ownedBy($owner)->active()
            ->where('type', '!=', MedicalProviderType::Transit->value)
            ->get(['name', 'excel_name']);
        $families = FamilyMember::query()->ownedBy($owner)->active()->get(['name', 'excel_name']);
        $names = fn ($records): array => array_values(array_unique(array_filter($records->flatMap(
            fn ($record): array => [$record->name, $record->excel_name])->all(), fn ($name): bool => filled($name))));

        return ['providers' => $names($providers), 'patients' => $names($families)];
    }
}
