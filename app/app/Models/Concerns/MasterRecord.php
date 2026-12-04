<?php

namespace App\Models\Concerns;

use App\Support\NameNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

/**
 * 家族・医療機関など、所有者ごとのマスタ共通処理。BelongsToOwner と併用する。
 *
 * - uuid: 作成時に自動採番し、以後変更不可。バックアップ／復元時の識別子（owner_id + uuid で一意）。
 * - normalized_name: name から自動計算（検索・重複判定用）。
 * - archived_at: 削除の代わりにアーカイブする。アーカイブしても過去の記録からは参照できる。
 *
 * @property string $uuid
 * @property string $name
 * @property string|null $excel_name
 * @property string $normalized_name
 * @property \Illuminate\Support\Carbon|null $archived_at
 *
 * @mixin Model
 */
trait MasterRecord
{
    public static function bootMasterRecord(): void
    {
        static::creating(static function (Model $model): void {
            if (blank($model->getAttribute('uuid'))) {
                $model->setAttribute('uuid', (string) Str::uuid());
            }
        });

        static::saving(static function (Model $model): void {
            $model->setAttribute('name', NameNormalizer::clean($model->getAttribute('name')));
            $model->setAttribute('normalized_name', NameNormalizer::normalize($model->getAttribute('name')));

            $excelName = NameNormalizer::clean($model->getAttribute('excel_name'));
            $model->setAttribute('excel_name', $excelName === '' ? null : $excelName);
        });

        static::updating(static function (Model $model): void {
            if ($model->isDirty('uuid')) {
                throw new LogicException('uuid は変更できません。');
            }
        });
    }

    public function initializeMasterRecord(): void
    {
        $this->mergeCasts(['archived_at' => 'datetime']);
    }

    public function isArchived(): bool
    {
        return $this->getAttribute('archived_at') !== null;
    }

    public function archive(): void
    {
        if (! $this->isArchived()) {
            $this->setAttribute('archived_at', $this->freshTimestamp());
            $this->save();
        }
    }

    public function unarchive(): void
    {
        if ($this->isArchived()) {
            $this->setAttribute('archived_at', null);
            $this->save();
        }
    }

    /** Excel 出力で使う名称（未設定なら name）。Excel 側の文字数上限は出力時に確認する。 */
    public function excelLabel(): string
    {
        return filled($this->getAttribute('excel_name'))
            ? (string) $this->getAttribute('excel_name')
            : (string) $this->getAttribute('name');
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('archived_at'));
    }

    public function scopeArchived(Builder $query): void
    {
        $query->whereNotNull($query->qualifyColumn('archived_at'));
    }

    /**
     * 選択肢として出す範囲: 有効なもの ＋ 既に選択済みのもの（アーカイブ済みでも過去記録の表示・編集用に残す）。
     * 所有者の絞り込み（ownedBy）は呼び出し側で必ず併用する。
     */
    public function scopeSelectable(Builder $query, int|string|null $includeId = null): void
    {
        $query->where(function (Builder $q) use ($includeId): void {
            $q->whereNull($q->qualifyColumn('archived_at'));

            if ($includeId !== null && $includeId !== '') {
                $q->orWhere($q->qualifyColumn($this->getKeyName()), $includeId);
            }
        });
    }

    /** 正規化済み名称での部分一致検索。完全一致 → 前方一致 → その他の順に並べる。 */
    public function scopeSearchName(Builder $query, ?string $term): void
    {
        $normalized = NameNormalizer::normalize($term);
        $column = $query->qualifyColumn('normalized_name');

        if ($normalized !== '') {
            $escape = NameNormalizer::LIKE_ESCAPE;
            $query->whereRaw("{$column} like ? escape '{$escape}'", [NameNormalizer::containsPattern($normalized)])
                ->orderByRaw(
                    "case when {$column} = ? then 0 when {$column} like ? escape '{$escape}' then 1 else 2 end",
                    [$normalized, NameNormalizer::prefixPattern($normalized)],
                );
        }

        $query->orderBy($column)->orderBy($query->qualifyColumn($this->getKeyName()));
    }

    /** 正規化後の名称が一致するもの（重複候補）。 */
    public function scopeSameNameAs(Builder $query, string $name): void
    {
        $query->where($query->qualifyColumn('normalized_name'), NameNormalizer::normalize($name));
    }
}
