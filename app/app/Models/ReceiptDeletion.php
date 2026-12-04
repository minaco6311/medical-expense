<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * DB 確定後に private ディスクから消すファイルの削除待ち（永続）。
 * 削除に成功すると行ごと消える。失敗すると attempts / last_error が残り、再試行できる。
 *
 * @property int $id
 * @property int $owner_id
 * @property string $storage_key
 * @property int $attempts
 * @property string|null $last_error
 */
class ReceiptDeletion extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'attempts' => 'integer',
            'last_attempted_at' => 'datetime',
        ];
    }

    /** 削除待ちに登録する（同じキーは 1 行）。呼び出し元のトランザクションに参加する。 */
    public static function schedule(int $ownerId, string $storageKey): self
    {
        $existing = static::query()->where('storage_key', $storageKey)->first();
        if ($existing !== null) {
            return $existing;
        }

        $row = new static;
        $row->forceFill(['owner_id' => $ownerId, 'storage_key' => $storageKey, 'attempts' => 0])->save();

        return $row;
    }
}
