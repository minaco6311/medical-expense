<?php

namespace App\Models;

use App\Enums\CompensationKind;
use App\Models\Concerns\BelongsToOwner;
use App\Models\Contracts\Ownable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use LogicException;

/**
 * 補填（給付）。複数の記録に配賦できる（合成可）。作成・更新・削除は CompensationRecorder 経由。
 *
 * @property int $id
 * @property int $owner_id
 * @property string $uuid
 * @property int $target_year
 * @property CompensationKind $kind
 * @property int $amount
 * @property string|null $notes
 */
class Compensation extends Model implements Ownable
{
    use BelongsToOwner;

    protected $table = 'compensations';

    /** owner_id / uuid は fillable に含めない。 */
    protected $fillable = ['target_year', 'kind', 'amount', 'notes'];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'target_year' => 'integer',
            'amount' => 'integer',
            'kind' => CompensationKind::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (Compensation $compensation): void {
            if (blank($compensation->getAttribute('uuid'))) {
                $compensation->setAttribute('uuid', (string) Str::uuid());
            }
        });

        static::updating(static function (Compensation $compensation): void {
            if ($compensation->isDirty('uuid')) {
                throw new LogicException('uuid は変更できません。');
            }
        });

        static::saving(static function (Compensation $compensation): void {
            $notes = $compensation->getAttribute('notes');
            $compensation->setAttribute('notes', is_string($notes) && trim($notes) !== '' ? trim($notes) : null);

            if ($compensation->amount !== null && $compensation->amount < 0) {
                throw new LogicException('金額は0円以上にしてください。');
            }
        });
    }

    /** @return HasMany<CompensationAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(CompensationAllocation::class, 'compensation_id');
    }
}
