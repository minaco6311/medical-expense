<?php

namespace App\Services\Receipts\Drafts;

use App\Enums\ExpenseCategory;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
    /** 新しい医療機関として登録するときに選べる種別（交通費のときは交通機関）。 */
    public const NEW_PROVIDER_TYPES = ['hospital', 'dental', 'pharmacy', 'care', 'other'];

    /** 直近の save() で新規登録した医療機関（既存を使った場合は null）。 */
    public ?MedicalProvider $createdProvider = null;

    public function __construct(
        private readonly ExpenseRecorder $recorder,
        private readonly ExpenseFormValidator $validator,
        private readonly DuplicateExpenses $duplicateExpenses,
    ) {}

    public function suggestions(User $owner, ReceiptDraft $draft, MedicalExpense $expense): array
    {
        $expense->loadMissing('receipt');
        $raw = $draft->candidatesFor($expense->receipt);
        $candidates = [
            'provider' => array_values($raw['provider'] ?? []),
            'patient' => array_values($raw['patient'] ?? []),
            'date' => array_values($raw['date'] ?? []),
            'amount' => array_values(array_map('intval', $raw['amount'] ?? [])),
            'category' => array_values(array_intersect($raw['category'] ?? [], ExpenseCategory::values())),
        ];

        $familyMasters = FamilyMember::query()->ownedBy($owner)->active()->get()->all();
        $familyKeys = array_map(NameNormalizer::normalize(...), $candidates['patient']);
        $families = array_values(array_filter($familyMasters, fn (FamilyMember $member): bool =>
            in_array($member->normalized_name, $familyKeys, true)
            || ($member->excel_name && in_array(NameNormalizer::normalize($member->excel_name), $familyKeys, true))));

        $providerMasters = MedicalProvider::query()->ownedBy($owner)->active()
            ->where('type', '!=', MedicalProviderType::Transit->value)->get()->all();
        [$providers, $possibleProviders] = $this->matchProviders($providerMasters, $candidates['provider']);

        $amountRequiresReview = ($raw['amount_requires_review'] ?? false) === true;
        // 一致する登録がない読み取り結果は、その場で新規登録できるよう名称と種別の初期値にする。
        $newProviderName = $providers === [] && $candidates['provider'] !== [] ? $candidates['provider'][0] : '';
        $prefill = [
            'family_member_id' => count($families) === 1 ? (int) $families[0]->getKey() : null,
            'medical_provider_id' => count($providers) === 1 ? (int) $providers[0]->getKey() : null,
            'paid_on' => $raw['preferred_date'] ?? (count($candidates['date']) === 1 ? $candidates['date'][0] : null),
            'paid_amount' => count($candidates['amount']) === 1 ? $candidates['amount'][0] : null,
            'categories' => isset($raw['preferred_category']) && in_array($raw['preferred_category'], $candidates['category'], true)
                ? [$raw['preferred_category']] : [],
        ];

        $newProvider = ['name' => $newProviderName, 'type' => self::guessProviderType($newProviderName)];

        return compact('candidates', 'families', 'providers', 'possibleProviders', 'prefill', 'amountRequiresReview', 'newProvider');
    }

    /** 名称の末尾などから医療機関の種別を推定する（利用者が変更できる初期値）。 */
    public static function guessProviderType(string $name): string
    {
        $name = NameNormalizer::normalize($name);

        return match (true) {
            preg_match('/薬局|ファーマシー|ドラッグ|調剤/u', $name) === 1 => MedicalProviderType::Pharmacy->value,
            preg_match('/歯科|デンタル/u', $name) === 1 => MedicalProviderType::Dental->value,
            preg_match('/介護|訪問看護|デイサービス/u', $name) === 1 => MedicalProviderType::Care->value,
            default => MedicalProviderType::Hospital->value,
        };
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
        $this->createdProvider = null;
        $newProvider = $this->newProviderInput($input);
        // 新しい医療機関がなければ従来どおり先に検証する。あれば登録と同じトランザクション内で検証する。
        $attributes = $newProvider === null ? $this->validator->validate($input, $owner, $expense) : null;

        $created = null;
        $saved = DB::transaction(function () use ($owner, $expense, $input, $attributes, $confirmed, $newProvider, &$created): MedicalExpense {
            $this->recorder->lockOwner($owner);
            $current = MedicalExpense::query()->ownedBy($owner)->findOrFail($expense->id);
            if (! $current->isDraft()) {
                return $current;
            }

            if ($newProvider !== null) {
                // 所有者ロック内で同名の登録を探すので、同時に確定しても重複登録しない。
                [$provider, $created] = $this->findOrCreateProvider($owner, $newProvider['name'], $newProvider['type']);
                $input['medical_provider_id'] = (string) $provider->getKey();
                // 検証・確認・保存のどれかで失敗すると、医療機関の登録も取り消される。
                $attributes = $this->validator->validate($input, $owner, $current);
            }

            return $this->recorder->update($owner, $current, $attributes, $confirmed);
        });
        $this->createdProvider = $created;

        return $saved;
    }

    /**
     * 医療機関が未選択で、新しい名称が入力されていれば [name, type] を返す。
     *
     * @param  array<string, mixed>  $input
     * @return array{name: string, type: string}|null
     */
    private function newProviderInput(array $input): ?array
    {
        if (filled($input['medical_provider_id'] ?? null)) {
            return null;
        }
        $name = NameNormalizer::clean(is_string($input['new_provider_name'] ?? null) ? $input['new_provider_name'] : '');
        if ($name === '') {
            return null;
        }
        if (mb_strlen($name) > 100) {
            throw ValidationException::withMessages(['new_provider_name' => '医療機関名は100文字以内で入力してください。']);
        }
        if (NameNormalizer::normalize($name) === '') {
            throw ValidationException::withMessages(['new_provider_name' => '医療機関名を入力してください。']);
        }

        $type = ($input['kind'] ?? null) === 'transit'
            ? MedicalProviderType::Transit->value
            : (is_string($input['new_provider_type'] ?? null) ? $input['new_provider_type'] : '');
        if ($type !== MedicalProviderType::Transit->value && ! in_array($type, self::NEW_PROVIDER_TYPES, true)) {
            $type = self::guessProviderType($name);
        }

        return ['name' => $name, 'type' => $type];
    }

    /**
     * 同じ所有者の同名（正規化後、または法人格を除いた施設名が一致）の登録があれば使い、なければ登録する。
     *
     * @return array{MedicalProvider, MedicalProvider|null} [使う医療機関, 新規登録したもの]
     */
    private function findOrCreateProvider(User $owner, string $name, string $type): array
    {
        $normalized = NameNormalizer::normalize($name);
        $facility = NameNormalizer::facility($name);
        $transit = $type === MedicalProviderType::Transit->value;
        $existing = MedicalProvider::query()->ownedBy($owner)
            ->where('type', $transit ? '=' : '!=', MedicalProviderType::Transit->value)
            ->orderByRaw('archived_at is not null')->orderBy('id')->get()
            ->first(fn (MedicalProvider $provider): bool => $provider->normalized_name === $normalized
                || (mb_strlen($facility) >= 2 && NameNormalizer::facility($provider->name) === $facility));

        if ($existing !== null) {
            $existing->unarchive();

            return [$existing, null];
        }

        $provider = $owner->medicalProviders()->create(['name' => $name, 'type' => $type]);

        return [$provider, $provider];
    }

    /**
     * @param  list<MedicalProvider>  $masters
     * @param  list<string>  $candidates
     * @return array{list<MedicalProvider>, list<MedicalProvider>}
     */
    private function matchProviders(array $masters, array $candidates): array
    {
        $matches = [];
        $partial = [];
        foreach ($candidates as $candidate) {
            $needle = NameNormalizer::facility($candidate);
            if (mb_strlen($needle) < 2) {
                continue;
            }
            foreach ($masters as $master) {
                $name = NameNormalizer::facility($master->name);
                $excel = NameNormalizer::facility($master->excel_name ?? '');
                if ($needle === $name || $needle === $excel) {
                    $matches[$master->id] = $master;
                } elseif ($name !== '' && min(mb_strlen($name), mb_strlen($needle)) >= 3
                    && (str_contains($name, $needle) || str_contains($needle, $name))) {
                    $partial[$master->id] = $master;
                }
            }
        }

        return [array_values($matches), array_values(array_diff_key($partial, $matches))];
    }
}
