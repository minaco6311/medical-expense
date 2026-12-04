<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Models\Contracts\Ownable;
use Illuminate\Database\Eloquent\Model;

/**
 * ユーザーごとの暦年（owner_id + year で一意）。
 *
 * filed_at が入っている年度は「申告済み」。その年度の記録の変更・削除・復元は確認を必須にする。
 *
 * @property int $id
 * @property int $owner_id
 * @property int $year
 * @property \Illuminate\Support\Carbon|null $filed_at
 */
class CalendarYear extends Model implements Ownable
{
    use BelongsToOwner;

    public const FIRST_SUPPORTED_YEAR = 1000;

    public const LAST_SUPPORTED_YEAR = 9999;

    /** filed_at は markFiled() / reopen() でのみ変更する。 */
    protected $fillable = [
        'year',
    ];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'year' => 'integer',
            'filed_at' => 'datetime',
        ];
    }

    public function isFiled(): bool
    {
        return $this->filed_at !== null;
    }

    public function markFiled(): void
    {
        if (! $this->isFiled()) {
            $this->filed_at = $this->freshTimestamp();
            $this->save();
        }
    }

    public function reopen(): void
    {
        if ($this->isFiled()) {
            $this->filed_at = null;
            $this->save();
        }
    }
}
