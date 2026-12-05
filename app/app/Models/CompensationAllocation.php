<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Models\Contracts\Ownable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 給付 × 記録の配賦額。書き込みは CompensationRecorder 経由（fillable なし）。
 *
 * @property int $id
 * @property int $owner_id
 * @property int $compensation_id
 * @property int $medical_expense_id
 * @property int $amount
 */
class CompensationAllocation extends Model implements Ownable
{
    use BelongsToOwner;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'compensation_id' => 'integer',
            'medical_expense_id' => 'integer',
            'amount' => 'integer',
        ];
    }

    /** @return BelongsTo<Compensation, $this> */
    public function compensation(): BelongsTo
    {
        return $this->belongsTo(Compensation::class);
    }

    /** @return BelongsTo<MedicalExpense, $this> */
    public function medicalExpense(): BelongsTo
    {
        return $this->belongsTo(MedicalExpense::class)->withTrashed();
    }
}
