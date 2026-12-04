<?php

namespace App\Services\Expenses;

use App\Enums\ExpenseCategory;
use App\Enums\ExpenseKind;
use App\Enums\ExpenseStatus;
use App\Enums\MedicalProviderType;
use App\Enums\TransitDirection;
use App\Models\FamilyMember;
use App\Models\MedicalExpense;
use App\Models\MedicalProvider;
use App\Models\User;
use App\Rules\OwnedRecord;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;

/**
 * 医療費・交通費フォームの入力検証と正規化。
 *
 * - 家族・機関は OwnedRecord で「ログインユーザーのもの」だけ許可する（他の所有者の ID は無効）。
 *   既存記録が参照しているアーカイブ済みのマスタは、その記録の編集に限り許可する。
 * - 下書き: 形式だけを確認し、未入力を許容する（後工程の OCR で作られる記録と同じ扱い）。
 * - 確定: 家族・機関・通院日・支払額が必須。交通費は経路と片道/往復も必須。対象の記録は区分が必須。
 * - 対象外: 対象額は 0 になる。対象の記録: 対象額は支払額以下（未入力なら支払額）。
 * - 金額はカンマ・円記号・全角数字を許容して整数円にする。
 */
final class ExpenseFormValidator
{
    public const MAX_AMOUNT = 999_999_999;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> MedicalExpense に渡せる項目（owner_id / request_id は含まない）
     *
     * @throws ValidationException
     */
    public function validate(array $input, User $owner, ?MedicalExpense $existing = null): array
    {
        $input = $this->normalizeInput($input);

        $confirmed = ($input['status'] ?? null) === ExpenseStatus::Confirmed->value;
        $transit = ($input['kind'] ?? null) === ExpenseKind::Transit->value;
        $excluded = filter_var($input['excluded'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $control = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

        $validator = Validator::make($input, [
            'kind' => ['required', Rule::in(array_keys(ExpenseKind::options()))],
            'status' => ['required', Rule::in(array_keys(ExpenseStatus::options()))],
            'family_member_id' => [
                Rule::requiredIf($confirmed), 'nullable',
                new OwnedRecord(FamilyMember::class, $owner, allowArchivedId: $existing?->family_member_id),
            ],
            'medical_provider_id' => [
                Rule::requiredIf($confirmed), 'nullable',
                new OwnedRecord(MedicalProvider::class, $owner, allowArchivedId: $existing?->medical_provider_id),
            ],
            'paid_on' => [Rule::requiredIf($confirmed), 'nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
            'paid_amount' => [Rule::requiredIf($confirmed), 'nullable', 'integer', 'min:0', 'max:'.self::MAX_AMOUNT],
            'eligible_amount' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_AMOUNT],
            'excluded' => ['nullable', 'boolean'],
            'categories' => ['nullable', 'array', 'max:'.count(ExpenseCategory::cases())],
            'categories.*' => ['string', Rule::in(ExpenseCategory::values()), 'distinct'],
            'notes' => ['nullable', 'string', 'max:1000', 'not_regex:'.$control],
            'transit_route' => [Rule::requiredIf($confirmed && $transit), 'nullable', 'string', 'max:255', 'not_regex:/\p{Cc}/u'],
            'transit_direction' => [Rule::requiredIf($confirmed && $transit), 'nullable', Rule::in(array_keys(TransitDirection::options()))],
        ], $this->messages(), $this->attributes());

        $validator->after(function (ValidatorInstance $v) use ($input, $owner, $confirmed, $excluded, $transit): void {
            $errors = $v->errors();

            if (! $excluded && ! $errors->has('eligible_amount') && ! $errors->has('paid_amount')
                && isset($input['eligible_amount'], $input['paid_amount'])
                && (int) $input['eligible_amount'] > (int) $input['paid_amount']) {
                $errors->add('eligible_amount', '対象額は支払額以下にしてください。');
            }

            $hasCategories = is_array($input['categories'] ?? null) && $input['categories'] !== [];
            if ($confirmed && ! $excluded && ! $hasCategories && ! $errors->has('categories')) {
                $errors->add('categories', '医療費控除の対象にする記録は、区分を1つ以上選んでください（対象外にする場合は「対象外」にチェックしてください）。');
            }

            if ($transit && isset($input['medical_provider_id']) && ! $errors->has('medical_provider_id')
                && ! MedicalProvider::query()->ownedBy($owner)->whereKey((int) $input['medical_provider_id'])
                    ->where('type', MedicalProviderType::Transit->value)->exists()) {
                $errors->add('medical_provider_id', '交通費の支払先には種別が交通機関の登録を選んでください。');
            }
        });

        $valid = $validator->validate();

        $kind = ExpenseKind::from($valid['kind']);
        $paid = isset($valid['paid_amount']) ? (int) $valid['paid_amount'] : null;
        $eligible = isset($valid['eligible_amount']) ? (int) $valid['eligible_amount'] : null;
        $categories = $valid['categories'] ?? null;

        return [
            'kind' => $kind->value,
            'status' => $valid['status'],
            'family_member_id' => isset($valid['family_member_id']) ? (int) $valid['family_member_id'] : null,
            'medical_provider_id' => isset($valid['medical_provider_id']) ? (int) $valid['medical_provider_id'] : null,
            'paid_on' => $valid['paid_on'] ?? null,
            'paid_amount' => $paid,
            'eligible_amount' => $excluded ? 0 : $eligible,
            'excluded' => $excluded,
            'categories' => is_array($categories) && $categories !== [] ? array_values($categories) : null,
            'notes' => $valid['notes'] ?? null,
            'transit_route' => $kind === ExpenseKind::Transit ? ($valid['transit_route'] ?? null) : null,
            'transit_direction' => $kind === ExpenseKind::Transit ? ($valid['transit_direction'] ?? null) : null,
        ];
    }

    /** @param array<string, mixed> $input */
    private function normalizeInput(array $input): array
    {
        foreach (['paid_amount', 'eligible_amount'] as $key) {
            if (isset($input[$key]) && is_string($input[$key])) {
                $value = trim(mb_convert_kana($input[$key], 'ns'));
                $value = str_replace('，', ',', $value);
                $input[$key] = preg_match('/\A[¥￥]?\s*(?:[0-9]{1,3}(?:,[0-9]{3})+|[0-9]+)\s*円?\z/u', $value)
                    ? preg_replace('/[^0-9]/', '', $value)
                    : $value;
            }
        }

        // 空文字は未入力（null）として扱う。
        foreach ($input as $key => $value) {
            if ($value === '' && $key !== 'excluded') {
                $input[$key] = null;
            }
        }

        if (is_array($input['categories'] ?? null)) {
            // チェックボックスの hidden 空値などを除く（重複はそのまま残して検証で拒否する）。
            $input['categories'] = array_values(array_filter($input['categories'], fn ($c) => $c !== null && $c !== ''));
        }

        return $input;
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'required' => ':attributeを入力してください。',
            'string' => ':attributeは文字列で入力してください。',
            'max.string' => ':attributeは:max文字以内で入力してください。',
            'max.numeric' => ':attributeは:max以下で入力してください。',
            'max.array' => ':attributeの選択数が多すぎます。',
            'min.numeric' => ':attributeは:min以上で入力してください。',
            'integer' => ':attributeは整数（円）で入力してください。',
            'boolean' => ':attributeの値が正しくありません。',
            'array' => ':attributeの形式が正しくありません。',
            'date_format' => ':attributeは YYYY-MM-DD 形式の正しい日付で入力してください。',
            'after_or_equal' => ':attributeは1000年1月1日以降にしてください。',
            'before_or_equal' => ':attributeは9999年12月31日以前にしてください。',
            'in' => ':attributeを選択肢から選んでください。',
            'distinct' => '区分が重複しています。同じ区分は1回だけ選んでください。',
            'not_regex' => ':attributeに使用できない文字が含まれています。',
        ];
    }

    /** @return array<string, string> */
    private function attributes(): array
    {
        return [
            'kind' => '種別',
            'status' => '状態',
            'family_member_id' => '家族',
            'medical_provider_id' => '医療機関・交通機関',
            'paid_on' => '通院日',
            'paid_amount' => '支払額',
            'eligible_amount' => '対象額',
            'excluded' => '対象外',
            'categories' => '区分',
            'categories.*' => '区分',
            'notes' => '備考',
            'transit_route' => '区間',
            'transit_direction' => '片道/往復',
        ];
    }
}
