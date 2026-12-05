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

    public static function selected(mixed $year): int
    {
        return is_string($year) && ctype_digit($year)
            && (int) $year >= self::FIRST_SUPPORTED_YEAR && (int) $year <= self::LAST_SUPPORTED_YEAR
            ? (int) $year
            : (int) now()->year;
    }

    /** @return list<int> */
    public static function options(User $owner, int $selected, array $additional = []): array
    {
        $years = array_merge(
            [$selected, (int) now()->year],
            $additional,
            $owner->calendarYears()->pluck('year')->all(),
            $owner->compensations()->distinct()->pluck('target_year')->all(),
            $owner->medicalExpenses()->whereNotNull('paid_on')
                ->selectRaw('SUBSTR(paid_on, 1, 4) as paid_year')->distinct()->pluck('paid_year')->all(),
        );
        $years = array_unique(array_map('intval', $years));
        rsort($years);

        return $years;
    }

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
