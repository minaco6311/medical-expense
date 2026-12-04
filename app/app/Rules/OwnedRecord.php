<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;

/**
 * フォームから送られた ID が「ログイン中ユーザーが所有するレコード」かを検証する。
 * 他の所有者の ID・存在しない ID は区別せず同じメッセージで拒否する（相手の情報を返さない）。
 *
 * 例（後続の記録フォーム）:
 *   'family_member_id' => ['required', new OwnedRecord(FamilyMember::class, $user, allowArchivedId: $record?->family_member_id)]
 *
 * アーカイブ済みは原則拒否。ただし既存記録が元々参照している ID（allowArchivedId）は過去記録の編集のため許可する。
 */
final class OwnedRecord implements ValidationRule
{
    /**
     * @param  class-string<Model>  $modelClass  BelongsToOwner / MasterRecord を使うモデル
     */
    public function __construct(
        private readonly string $modelClass,
        private readonly User $owner,
        private readonly int|string|null $allowArchivedId = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            $fail('選択された :attribute は無効です。');

            return;
        }

        $query = $this->modelClass::query()->ownedBy($this->owner)->whereKey((int) $value);

        if (method_exists($this->modelClass, 'scopeSelectable')) {
            $query->selectable($this->allowArchivedId);
        }

        if (! $query->exists()) {
            $fail('選択された :attribute は無効です。');
        }
    }
}
