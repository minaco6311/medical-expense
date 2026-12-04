<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Models\Contracts\Ownable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 領収書画像（MedicalExpense ごとに 1 枚）。画像本体は private ディスクにあり、URL は発行しない。
 * 属性はすべて ReceiptService が forceFill で設定する（mass assignment 不可）。
 *
 * @property int $id
 * @property int $owner_id
 * @property int $medical_expense_id
 * @property string $uuid
 * @property string $mime
 * @property int $size
 * @property int $width
 * @property int $height
 * @property string $hash
 * @property string $storage_key
 * @property string $preview_key
 */
class Receipt extends Model implements Ownable
{
    use BelongsToOwner;

    protected $fillable = [];

    protected $hidden = ['storage_key', 'preview_key', 'hash'];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'medical_expense_id' => 'integer',
            'size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    /** @return BelongsTo<MedicalExpense, $this> */
    public function medicalExpense(): BelongsTo
    {
        return $this->belongsTo(MedicalExpense::class);
    }
}
