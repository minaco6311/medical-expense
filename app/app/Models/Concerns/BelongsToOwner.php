<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * 業務テーブル共通の所有者（owner_id）基盤。
 *
 * - owner_id は $fillable に含めず、$user->relation()->create() で設定する。
 * - 保存後の owner_id 変更は禁止する。
 *
 * @mixin Model
 */
trait BelongsToOwner
{
    public static function bootBelongsToOwner(): void
    {
        static::updating(static function (Model $model): void {
            if ($model->isDirty('owner_id')) {
                throw new LogicException('owner_id は変更できません。');
            }
        });
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** 指定ユーザーが所有するレコードに限定する。 */
    public function scopeOwnedBy(Builder $query, User $owner): void
    {
        $query->where($query->qualifyColumn('owner_id'), $owner->getKey());
    }

    public function isOwnedBy(?User $user): bool
    {
        return $user !== null
            && $this->getAttribute('owner_id') !== null
            && (int) $this->getAttribute('owner_id') === (int) $user->getKey();
    }
}
