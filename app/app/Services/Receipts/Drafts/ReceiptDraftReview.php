<?php

namespace App\Services\Receipts\Drafts;

use App\Enums\ExpenseStatus;
use App\Enums\MedicalProviderType;
use App\Models\FamilyMember;
use App\Models\MedicalExpense;
use App\Models\MedicalProvider;
use App\Models\ReceiptDraft;
use App\Models\User;
use App\Services\Expenses\ConfirmationRequired;
use App\Services\Expenses\DuplicateExpenses;
use App\Services\Expenses\ExpenseFormValidator;
use App\Services\Expenses\ExpenseRecorder;
use App\Support\NameNormalizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * 下書きの確認画面のための材料（候補・既存マスタとの照合・欠損項目）と、修正しての保存・確定・重複警告。
 *
 * - 候補は初期値の提案にすぎない。利用者が画像と見比べて明示的に確定するまで記録は下書きのまま。
 * - マスタとの照合は NameNormalizer の正規化（NFKC・空白除去・小文字）で行い、所有者のマスタだけを対象にする。
 * - 重複警告は所有者の中だけで見る: 同じ画像のハッシュ、または 家族・医療機関・日付・金額 がすべて同じ別の記録。
 *   確認（confirm[duplicate]）があれば別件として登録できる。
 * - 書き込みは ExpenseFormValidator と ExpenseRecorder::update を通す（0円・高額・申告済み年度の確認もそのまま働く）。
 */
final class ReceiptDraftReview
{
    public function __construct(
        private readonly ExpenseRecorder $recorder,
        private readonly ExpenseFormValidator $validator,
        private readonly DuplicateExpenses $duplicateExpenses,
    ) {}

    /**
     * @return array{
     *     candidates: array{provider: list<string>, patient: list<string>, date: list<string>, amount: list<int>},
     *     families: list<FamilyMember>,
     *     providers: list<MedicalProvider>,
     *     prefill: array{family_member_id: int|null, medical_provider_id: int|null, paid_on: string|null, paid_amount: int|null},
     *     missing: list<string>,
     * }
     */
    public function suggestions(User $owner, ReceiptDraft $draft, MedicalExpense $expense): array
    {
        $expense->loadMissing('receipt');
        $raw = $draft->receipt_uuid === $expense->receipt?->uuid ? ($draft->candidates ?? []) : [];
        $candidates = [
            'provider' => array_values($raw['provider'] ?? []),
            'patient' => array_values($raw['patient'] ?? []),
            'date' => array_values($raw['date'] ?? []),
            'amount' => array_values(array_map('intval', $raw['amount'] ?? [])),
        ];

        $families = $this->matches(FamilyMember::query()->ownedBy($owner)->active()->get()->all(), $candidates['patient']);
        $providers = $this->matches(
            MedicalProvider::query()->ownedBy($owner)->active()->where('type', '!=', MedicalProviderType::Transit->value)->get()->all(),
            $candidates['provider'],
        );

        $prefill = [
            'family_member_id' => count($families) === 1 ? (int) $families[0]->getKey() : null,
            'medical_provider_id' => count($providers) === 1 ? (int) $providers[0]->getKey() : null,
            'paid_on' => $candidates['date'][0] ?? null,
            'paid_amount' => $candidates['amount'][0] ?? null,
        ];

        $missing = [];
        foreach ([
            'family_member_id' => '家族', 'medical_provider_id' => '医療機関', 'paid_on' => '通院日（支払日）', 'paid_amount' => '支払額',
        ] as $field => $label) {
            $current = match ($field) {
                'paid_on' => $expense->paid_on?->format('Y-m-d'),
                default => $expense->getAttribute($field),
            };
            if ($current === null && $prefill[$field] === null) {
                $missing[] = $label;
            }
        }

        return compact('candidates', 'families', 'providers', 'prefill', 'missing');
    }

    /**
     * 所有者内の重複の説明（なければ空）。この記録自身と、ゴミ箱の記録は数えない。
     *
     * @param  array<string, mixed>  $attributes  ExpenseFormValidator が返した項目
     * @return list<string>
     */
    public function duplicates(User $owner, MedicalExpense $expense, array $attributes): array
    {
        return $this->duplicateExpenses->warnings($owner, $expense, $attributes);
    }

    /**
     * 利用者が修正した内容で保存する。$confirm = true のときだけ確定（status=confirmed）にする。
     *
     * @param  array<string, mixed>  $input  フォーム入力（status は無視する）
     * @param  list<string>  $confirmed  確認済みのキー（amount / filed_year / duplicate）
     *
     * @throws \Illuminate\Validation\ValidationException
     * @throws ConfirmationRequired
     */
    public function save(User $owner, ReceiptDraft $draft, array $input, array $confirmed, bool $confirm): MedicalExpense
    {
        $expense = MedicalExpense::query()->ownedBy($owner)->whereKey($draft->medical_expense_id)->firstOrFail();
        abort_unless($expense->isDraft(), 404);

        $input['status'] = ($confirm ? ExpenseStatus::Confirmed : ExpenseStatus::Draft)->value;
        $attributes = $this->validator->validate($input, $owner, $expense);

        return DB::transaction(function () use ($owner, $expense, $attributes, $confirmed): MedicalExpense {
            $this->recorder->lockOwner($owner);
            $current = MedicalExpense::query()->ownedBy($owner)->findOrFail($expense->id);

            return $current->isDraft()
                ? $this->recorder->update($owner, $current, $attributes, $confirmed)
                : $current;
        });
    }

    /**
     * 正規化した名称で、候補に一致する・包含するマスタ。完全一致を先に並べる。
     *
     * @template T of Model
     *
     * @param  list<T>  $masters
     * @param  list<string>  $candidates
     * @return list<T>
     */
    private function matches(array $masters, array $candidates): array
    {
        $exact = [];
        $partial = [];

        foreach ($candidates as $candidate) {
            $needle = NameNormalizer::normalize($candidate);
            if (mb_strlen($needle) < 2) {
                continue;
            }
            foreach ($masters as $master) {
                $name = (string) $master->getAttribute('normalized_name');
                if ($name === '') {
                    continue;
                }
                if ($name === $needle) {
                    $exact[$master->getKey()] = $master;
                } elseif (str_contains($name, $needle) || (mb_strlen($name) >= 3 && str_contains($needle, $name))) {
                    $partial[$master->getKey()] = $master;
                }
            }
        }

        return array_values($exact !== [] ? $exact : $partial);
    }
}
