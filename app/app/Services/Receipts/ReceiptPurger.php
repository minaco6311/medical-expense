<?php

namespace App\Services\Receipts;

use App\Models\Receipt;
use App\Models\ReceiptDeletion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ストレージ上の画像の削除（DB 確定後）と、失敗時の永続的な削除待ち・再試行。
 *
 * 削除待ち（receipt_deletions）は DB の変更と同じトランザクションで登録される。ここでは
 * 登録済みの行ごとに「キーが所有者のものか」「現在の領収書が参照していないか」を確認してから消し、
 * 成功したら行を消す。失敗したら attempts と last_error を残して再試行（receipts:purge-pending）に回す。
 * このクラスのメソッドは削除の失敗で例外を投げない（呼び出し元の処理を失敗させないため）。
 */
final class ReceiptPurger
{
    public function __construct(private readonly ReceiptStorage $storage) {}

    /** @param list<string> $keys */
    public function purgeAfterCommit(int $ownerId, array $keys): void
    {
        if ($keys === []) {
            return;
        }

        DB::afterCommit(function () use ($ownerId, $keys): void {
            try {
                $this->purgeKeys($ownerId, $keys);
            } catch (Throwable) {
                Log::warning('Pending receipt cleanup could not run.');
            }
        });
    }

    /**
     * 登録済みの削除待ちのうち指定キーを今すぐ削除する。
     *
     * @param  list<string>  $keys
     */
    public function purgeKeys(int $ownerId, array $keys): int
    {
        if ($keys === []) {
            return 0;
        }

        $done = 0;
        foreach (ReceiptDeletion::query()->where('owner_id', $ownerId)->whereIn('storage_key', $keys)->get() as $row) {
            $done += $this->attempt($row) ? 1 : 0;
        }

        return $done;
    }

    /**
     * 再試行用。残っている削除待ちをすべて（または古い順に limit 件）試す。
     *
     * @return array{deleted: int, failed: int}
     */
    public function purgePending(?int $limit = null): array
    {
        $query = ReceiptDeletion::query()->orderBy('id');
        if ($limit !== null) {
            $query->limit($limit);
        }

        $result = ['deleted' => 0, 'failed' => 0];
        foreach ($query->get() as $row) {
            $result[$this->attempt($row) ? 'deleted' : 'failed']++;
        }

        return $result;
    }

    /**
     * DB に参照されなかったファイル（DB 失敗時に書いただけの新画像）を回収する。
     * 削除できなければ永続の削除待ちに登録する（登録も失敗する場合は諦める。ログに残す）。
     *
     * @param  list<string>  $keys
     */
    public function discardOrphans(int $ownerId, array $keys): void
    {
        foreach ($keys as $key) {
            try {
                if (! ReceiptStorage::keyBelongsTo($key, $ownerId)) {
                    continue;
                }
                $this->storage->delete($key);
            } catch (Throwable) {
                try {
                    $row = ReceiptDeletion::schedule($ownerId, $key);
                    $this->recordFailure($row, 'ストレージで画像を削除できませんでした。');
                } catch (Throwable) {
                    Log::warning('Receipt cleanup could not be scheduled.');
                }
            }
        }
    }

    private function attempt(ReceiptDeletion $row): bool
    {
        if (! ReceiptStorage::keyBelongsTo($row->storage_key, $row->owner_id)) {
            // 所有者と一致しないキーは決して消さない。人が確認できるよう行は残す。
            $this->recordFailure($row, '所有者とキーが一致しないため削除しませんでした。');

            return false;
        }

        $inUse = Receipt::query()
            ->where(fn ($q) => $q->where('storage_key', $row->storage_key)->orWhere('preview_key', $row->storage_key))
            ->exists();
        if ($inUse) {
            // 現在の領収書が使っているファイルは消さない。待ちだけ取り消す。
            $row->delete();

            return true;
        }

        try {
            $this->storage->delete($row->storage_key);
        } catch (Throwable) {
            $this->recordFailure($row, 'ストレージで画像を削除できませんでした。');

            return false;
        }

        $row->delete();

        return true;
    }

    private function recordFailure(ReceiptDeletion $row, string $message): void
    {
        $row->forceFill([
            'attempts' => $row->attempts + 1,
            'last_error' => $message,
            'last_attempted_at' => now(),
        ])->save();
    }
}
