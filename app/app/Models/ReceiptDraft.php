<?php

namespace App\Models;

use App\Enums\DraftState;
use App\Models\Concerns\BelongsToOwner;
use App\Models\Contracts\Ownable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 領収書画像 1 枚ぶんの下書きの OCR 状態と候補。属性はすべて ReceiptDraftService が forceFill で設定する。
 * OCR 本文は保存しない（抽出した候補だけ）。
 *
 * @property int $id
 * @property int $owner_id
 * @property int $medical_expense_id
 * @property string $operation_id
 * @property int $ordinal
 * @property DraftState $state
 * @property string|null $receipt_uuid
 * @property array{provider?: list<string>, patient?: list<string>, date?: list<string>, amount?: list<int>, category?: list<string>, preferred_date?: string, preferred_category?: string, amount_requires_review?: true}|null $candidates
 * @property string|null $failure_code
 * @property int $attempts
 * @property string|null $claim_token
 * @property CarbonImmutable|null $processing_started_at
 * @property CarbonImmutable|null $processed_at
 */
class ReceiptDraft extends Model implements Ownable
{
    use BelongsToOwner;

    protected $fillable = [];

    protected $hidden = ['claim_token'];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'medical_expense_id' => 'integer',
            'ordinal' => 'integer',
            'attempts' => 'integer',
            'state' => DraftState::class,
            'candidates' => 'array',
            'processing_started_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<MedicalExpense, $this> */
    public function medicalExpense(): BelongsTo
    {
        return $this->belongsTo(MedicalExpense::class);
    }

    /** 利用者が内容を確定するまでは「未確認」。 */
    public function isUnconfirmed(): bool
    {
        return $this->medicalExpense?->isDraft() ?? false;
    }

    /** 削除済みの画像から保持した候補は、別の画像を追加するまで使える。 */
    public function candidatesFor(?Receipt $receipt): array
    {
        return $this->state === DraftState::Completed && $this->receipt_uuid === $receipt?->uuid
            ? ($this->candidates ?? []) : [];
    }

    public function failureMessage(): ?string
    {
        return match ($this->failure_code) {
            null => null,
            'timeout' => '読み取りに時間がかかりすぎて中断しました。',
            'unavailable' => '読み取り機能を利用できません。',
            'no_text' => '文字を読み取れませんでした（画像が不鮮明、または領収書が写っていない可能性があります）。',
            'no_candidates' => '文字は読み取れましたが、医療機関・氏名・支払日・支払額を見つけられませんでした。',
            'no_image' => '画像が見つかりません。',
            default => '読み取りに失敗しました。',
        };
    }
}
