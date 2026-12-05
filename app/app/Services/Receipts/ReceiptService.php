<?php

namespace App\Services\Receipts;

use App\Enums\DraftState;
use App\Models\MedicalExpense;
use App\Models\Receipt;
use App\Models\ReceiptDeletion;
use App\Models\ReceiptDraft;
use App\Models\User;
use App\Services\Expenses\ExpenseRecorder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Throwable;

/**
 * 領収書画像の登録・差替え・取り外し。Controller から分離してあり、工程 7（一括下書き・OCR）からも同じ入口で使う。
 *
 * 順序（DB とストレージを矛盾させない）:
 *  1. 画像を検証・再エンコードし、新しいファイルを private ディスクに書く（DB はまだ変更しない）。
 *  2. ExpenseRecorder の所有者ロック付きトランザクションで、参照（receipts 行）を作成/更新し、
 *     古いファイルを削除待ち（DB に永続）へ登録する。
 *  3. DB 確定後に古いファイルを削除する。失敗しても削除待ちが残り、receipts:purge-pending で再試行できる。
 *  DB 側が失敗したら、手順 1 の新しいファイルを回収する。
 */
final class ReceiptService
{
    public function __construct(
        private readonly ExpenseRecorder $recorder,
        private readonly ReceiptImageProcessor $processor,
        private readonly ReceiptStorage $storage,
        private readonly ReceiptPurger $purger,
    ) {}

    /**
     * アップロードされたファイルを検証して登録（既にあれば差替え）する。
     *
     * @param  list<string>  $confirmed
     *
     * @throws InvalidReceiptImage
     */
    public function attachUpload(User $owner, MedicalExpense $expense, UploadedFile $file, array $confirmed = []): Receipt
    {
        return $this->attach($owner, $expense, $this->processor->processUpload($file), $confirmed);
    }

    /**
     * 検証済みの画像を登録（既にあれば差替え）する。
     *
     * @param  list<string>  $confirmed
     */
    public function attach(User $owner, MedicalExpense $expense, ProcessedImage $image, array $confirmed = []): Receipt
    {
        // 他人の記録には、ファイルを書く前に拒否する。
        if (! $expense->isOwnedBy($owner)) {
            abort(404);
        }

        $stored = $this->storage->store($owner->getKey(), $image);

        try {
            [$receipt, $oldKeys] = $this->recorder->withLockedExpense(
                $owner,
                $expense,
                '変更',
                $confirmed,
                function (MedicalExpense $locked) use ($owner, $image, $stored): array {
                    $receipt = Receipt::query()
                        ->where('owner_id', $owner->getKey())
                        ->where('medical_expense_id', $locked->getKey())
                        ->lockForUpdate()
                        ->first();

                    $oldKeys = [];
                    if ($receipt === null) {
                        $receipt = new Receipt;
                        $receipt->forceFill(['owner_id' => $owner->getKey(), 'medical_expense_id' => $locked->getKey()]);
                    } else {
                        $oldKeys = [$receipt->storage_key, $receipt->preview_key];
                    }

                    $receipt->forceFill([
                        'uuid' => (string) Str::uuid(),
                        'mime' => $image->mime,
                        'size' => $image->size(),
                        'width' => $image->width,
                        'height' => $image->height,
                        'hash' => $image->hash(),
                        'storage_key' => $stored['storage_key'],
                        'preview_key' => $stored['preview_key'],
                    ])->save();

                    foreach ($oldKeys as $key) {
                        ReceiptDeletion::schedule($owner->getKey(), $key);
                    }

                    return [$receipt, $oldKeys];
                },
            );
        } catch (Throwable $e) {
            $this->purger->discardOrphans($owner->getKey(), array_values($stored));

            throw $e;
        }

        $this->purger->purgeAfterCommit($owner->getKey(), $oldKeys);

        return $receipt;
    }

    /** @param list<string> $confirmed */
    public function detach(User $owner, MedicalExpense $expense, string $expectedUuid, array $confirmed = []): void
    {
        $keys = $this->recorder->withLockedExpense($owner, $expense, '変更', $confirmed,
            function (MedicalExpense $locked) use ($owner, $expectedUuid): array {
                $receipt = $this->find($owner, $locked);
                if ($receipt === null) {
                    return [];
                }
                if ($receipt->uuid !== $expectedUuid) {
                    throw new ReceiptStorageFailure('表示していた画像は差し替えられています。現在の画像を確認してください。');
                }

                $draft = ReceiptDraft::query()->ownedBy($owner)->where('medical_expense_id', $locked->id)->lockForUpdate()->first();
                if ($draft !== null) {
                    $keepCandidates = $draft->state === DraftState::Completed && $draft->receipt_uuid === $receipt->uuid;
                    $draft->forceFill([
                        'state' => $keepCandidates ? DraftState::Completed : DraftState::Failed,
                        'receipt_uuid' => null,
                        'candidates' => $keepCandidates ? $draft->candidates : null,
                        'failure_code' => $keepCandidates ? null : 'no_image',
                        'claim_token' => null,
                        'processing_started_at' => null,
                        'processed_at' => $keepCandidates ? $draft->processed_at : null,
                    ])->save();
                }

                $keys = [$receipt->storage_key, $receipt->preview_key];
                foreach ($keys as $key) {
                    ReceiptDeletion::schedule($owner->getKey(), $key);
                }
                $receipt->delete();

                return $keys;
            },
        );

        $this->purger->purgeAfterCommit($owner->getKey(), $keys);
    }

    /** 所有者の記録の画像（なければ null）。他人の記録の画像は取得できない。 */
    public function find(User $owner, MedicalExpense $expense): ?Receipt
    {
        if (! $expense->isOwnedBy($owner)) {
            return null;
        }

        return Receipt::query()
            ->where('owner_id', $owner->getKey())
            ->where('medical_expense_id', $expense->getKey())
            ->first();
    }
}
