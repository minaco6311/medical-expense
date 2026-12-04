<?php

namespace App\Models;

use App\Enums\ExpenseCategory;
use App\Enums\ExpenseKind;
use App\Enums\ExpenseStatus;
use App\Enums\TransitDirection;
use App\Models\Concerns\BelongsToOwner;
use App\Models\Contracts\Ownable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use LogicException;

/**
 * 医療費・交通費の記録。
 *
 * - 下書きは家族・機関・日・金額・区分が NULL でもよい（後工程の OCR が作る）。
 * - 保存時に整合を保つ: 対象外なら eligible_amount=0 / 区分は定義順・重複なし / 医療費では交通費項目を消す。
 * - 作成・更新は App\Services\Expenses\ExpenseRecorder（所有者行ロック付きトランザクション）経由で行う。
 *
 * @property int $id
 * @property int $owner_id
 * @property string $uuid
 * @property int|null $family_member_id
 * @property int|null $medical_provider_id
 * @property CarbonImmutable|null $paid_on
 * @property int|null $paid_amount
 * @property int|null $eligible_amount
 * @property bool $excluded
 * @property list<string>|null $categories
 * @property string|null $notes
 * @property ExpenseKind $kind
 * @property string|null $transit_route
 * @property TransitDirection|null $transit_direction
 * @property ExpenseStatus $status
 * @property string|null $request_id
 */
class MedicalExpense extends Model implements Ownable
{
    use BelongsToOwner;
    use SoftDeletes;

    /** owner_id / uuid / request_id は fillable に含めない（所有者は関連経由、他は forceFill）。 */
    protected $fillable = [
        'family_member_id',
        'medical_provider_id',
        'paid_on',
        'paid_amount',
        'eligible_amount',
        'excluded',
        'categories',
        'notes',
        'kind',
        'transit_route',
        'transit_direction',
        'status',
    ];

    protected $attributes = [
        'excluded' => false,
        'kind' => 'medical',
        'status' => 'draft',
    ];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'family_member_id' => 'integer',
            'medical_provider_id' => 'integer',
            'paid_amount' => 'integer',
            'eligible_amount' => 'integer',
            'excluded' => 'boolean',
            'categories' => 'array',
            'kind' => ExpenseKind::class,
            'transit_direction' => TransitDirection::class,
            'status' => ExpenseStatus::class,
        ];
    }

    /** DATE 列は常に Y-m-d で読み書きする（SQLite / MySQL で比較結果を揃えるため cast を使わない）。 */
    protected function paidOn(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?CarbonImmutable => $value === null || $value === ''
                ? null
                : CarbonImmutable::createFromFormat('Y-m-d', substr($value, 0, 10))->startOfDay(),
            set: static function (mixed $value): ?string {
                if ($value === null || $value === '') {
                    return null;
                }

                return ($value instanceof \DateTimeInterface
                    ? CarbonImmutable::instance($value)
                    : CarbonImmutable::parse((string) $value))->format('Y-m-d');
            },
        );
    }

    protected static function booted(): void
    {
        static::creating(static function (MedicalExpense $expense): void {
            if (blank($expense->getAttribute('uuid'))) {
                $expense->setAttribute('uuid', (string) Str::uuid());
            }
        });

        static::updating(static function (MedicalExpense $expense): void {
            if ($expense->isDirty('uuid')) {
                throw new LogicException('uuid は変更できません。');
            }
        });

        static::saving(static function (MedicalExpense $expense): void {
            $expense->normalizeForSave();
        });
    }

    private function normalizeForSave(): void
    {
        $categories = $this->getAttribute('categories');
        if (is_array($categories)) {
            $categories = array_values(array_intersect(ExpenseCategory::values(), array_map('strval', $categories)));
            $this->setAttribute('categories', $categories === [] ? null : $categories);
        }

        foreach (['notes', 'transit_route'] as $column) {
            $value = $this->getAttribute($column);
            $this->setAttribute($column, is_string($value) && trim($value) !== '' ? trim($value) : null);
        }

        if ($this->kind === ExpenseKind::Medical) {
            $this->setAttribute('transit_route', null);
            $this->setAttribute('transit_direction', null);
        }

        $paid = $this->paid_amount;
        if ($this->excluded) {
            $this->setAttribute('eligible_amount', 0);
        } elseif ($this->eligible_amount === null && $paid !== null) {
            $this->setAttribute('eligible_amount', $paid);
        }

        if ($paid !== null && $this->eligible_amount !== null && $this->eligible_amount > $paid) {
            throw new LogicException('対象額は支払額以下にしてください。');
        }
    }

    /** @return BelongsTo<FamilyMember, $this> */
    public function familyMember(): BelongsTo
    {
        return $this->belongsTo(FamilyMember::class);
    }

    /** @return BelongsTo<MedicalProvider, $this> */
    public function medicalProvider(): BelongsTo
    {
        return $this->belongsTo(MedicalProvider::class);
    }

    /** @return HasOne<Receipt, $this> */
    public function receipt(): HasOne
    {
        return $this->hasOne(Receipt::class, 'medical_expense_id');
    }

    public function isDraft(): bool
    {
        return $this->status === ExpenseStatus::Draft;
    }

    public function isTransit(): bool
    {
        return $this->kind === ExpenseKind::Transit;
    }

    /** 年度（通院日の年）。通院日が未入力なら null。 */
    public function year(): ?int
    {
        return $this->paid_on?->year;
    }

    /** 区分の表示名（例: 診療・治療、医薬品）。 */
    public function categoryLabels(): array
    {
        $options = ExpenseCategory::options();

        return array_values(array_map(fn (string $c): string => $options[$c] ?? $c, $this->categories ?? []));
    }
}
