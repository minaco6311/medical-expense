<?php

namespace App\Http\Controllers\Masters;

use App\Models\User;
use App\Support\NameNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as ValidatorInstance;
use Illuminate\View\View;

/**
 * 家族・医療機関マスタの共通コントローラ。
 *
 * - すべての取得は ownedBy(ログインユーザー) で絞り込む。他の所有者の ID は「存在しない」と同じ 404 にする。
 * - 削除はせずアーカイブ／解除する（過去の記録からの参照を保つ）。
 * - 正規化後の名称が同じものがあれば候補を示し、明示的に確認された場合のみ別件として保存する。
 */
abstract class MasterRecordController
{
    private const LIST_PER_PAGE = 50;

    private const CANDIDATE_LIMIT = 30;

    /** @return class-string<Model> */
    abstract protected function modelClass(): string;

    /** ルート名・URL の接頭辞（例: family-members）。 */
    abstract protected function routePrefix(): string;

    /** 画面に出す種別名（例: 家族）。 */
    abstract protected function label(): string;

    abstract protected function relation(User $owner): HasMany;

    /** 新規作成フォームの初期値を持つ未保存モデル。 */
    abstract protected function newRecord(): Model;

    /** @return array<string, mixed> name / excel_name 以外の項目のルール */
    abstract protected function extraRules(): array;

    /** @return array<string, string> */
    abstract protected function extraAttributes(): array;

    /** @return array<string, mixed> 候補 JSON に含める種別固有の項目 */
    abstract protected function extraCandidateFields(Model $record): array;

    public function index(Request $request): View
    {
        $term = $this->searchTerm($request);
        $status = in_array($request->query('status'), ['active', 'archived', 'all'], true)
            ? $request->query('status')
            : 'active';

        $records = $this->ownedQuery($request)
            ->when($status === 'active', fn (Builder $q) => $q->active())
            ->when($status === 'archived', fn (Builder $q) => $q->archived())
            ->searchName($term)
            ->paginate(self::LIST_PER_PAGE)
            ->withQueryString();

        return view('masters.index', $this->viewData([
            'records' => $records,
            'term' => $term,
            'status' => $status,
        ]));
    }

    /**
     * 検索・選択用の候補 JSON（ログインユーザーの分のみ）。
     * 既定は有効なもの＋selected（アーカイブ済みでも既存記録の選択値として含める）。
     */
    public function candidates(Request $request): JsonResponse
    {
        $term = $this->searchTerm($request);
        $normalized = NameNormalizer::normalize($term);
        $selected = $request->query('selected');
        $selected = is_string($selected) && ctype_digit($selected) ? (int) $selected : null;

        $records = $this->ownedQuery($request)
            ->when(! $request->boolean('include_archived'), fn (Builder $q) => $q->selectable($selected))
            ->searchName($term)
            ->limit(self::CANDIDATE_LIMIT)
            ->get();

        return response()->json([
            'data' => $records->map(fn (Model $record): array => [
                'id' => $record->getKey(),
                'uuid' => $record->uuid,
                'name' => $record->name,
                'excel_name' => $record->excel_name,
                'archived' => $record->isArchived(),
                'exact_match' => $normalized !== '' && $record->normalized_name === $normalized,
                'edit_url' => route($this->routePrefix().'.edit', $record),
                ...$this->extraCandidateFields($record),
            ])->values(),
        ]);
    }

    public function create(Request $request): View
    {
        return view('masters.form', $this->viewData(['record' => $this->newRecord()]));
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', $this->modelClass());

        $data = $this->validatedInput($request);

        if ($response = $this->duplicateResponse($request, $data['name'], null)) {
            return $response;
        }

        $record = $this->relation($request->user())->create($data);

        return $this->afterStore($request, $record);
    }

    protected function afterStore(Request $request, Model $record): RedirectResponse
    {
        return redirect()
            ->route($this->routePrefix().'.index')
            ->with('status', "{$this->label()}「{$record->name}」を登録しました。");
    }

    public function edit(Request $request, string $record): View
    {
        $model = $this->findOwned($request, $record, 'view');

        return view('masters.form', $this->viewData(['record' => $model]));
    }

    public function update(Request $request, string $record): RedirectResponse
    {
        $model = $this->findOwned($request, $record, 'update');
        $data = $this->validatedInput($request);

        $nameKeyChanged = NameNormalizer::normalize($data['name']) !== $model->normalized_name;
        if ($nameKeyChanged && ($response = $this->duplicateResponse($request, $data['name'], $model))) {
            return $response;
        }

        $oldName = $model->name;
        $model->fill($data)->save();

        $message = $oldName !== $model->name
            ? "{$this->label()}の名前を「{$oldName}」から「{$model->name}」に変更しました。過去の記録にも新しい名前で表示されます。"
            : "{$this->label()}「{$model->name}」を更新しました。";

        return redirect()->route($this->routePrefix().'.edit', $model)->with('status', $message);
    }

    public function archive(Request $request, string $record): RedirectResponse
    {
        $model = $this->findOwned($request, $record, 'update');
        $model->archive();

        return redirect()
            ->route($this->routePrefix().'.index')
            ->with('status', "{$this->label()}「{$model->name}」をアーカイブしました。新しい記録の選択肢には出ませんが、過去の記録からは引き続き参照できます。");
    }

    public function unarchive(Request $request, string $record): RedirectResponse
    {
        $model = $this->findOwned($request, $record, 'update');
        $model->unarchive();

        return redirect()
            ->route($this->routePrefix().'.edit', $model)
            ->with('status', "{$this->label()}「{$model->name}」のアーカイブを解除しました。");
    }

    protected function ownedQuery(Request $request): Builder
    {
        return $this->modelClass()::query()->ownedBy($request->user());
    }

    /** 他の所有者の ID・存在しない ID はどちらも 404（存在の有無も漏らさない）。 */
    protected function findOwned(Request $request, string $id, string $ability): Model
    {
        $model = $this->ownedQuery($request)->whereKey((int) $id)->firstOrFail();
        Gate::authorize($ability, $model);

        return $model;
    }

    /** @return array<string, mixed> モデルに渡す項目だけ（owner_id 等はフォームから受け取らない） */
    protected function validatedInput(Request $request): array
    {
        $messages = [
            'required' => ':attributeを入力してください。',
            'string' => ':attributeは文字列で入力してください。',
            'max' => ':attributeは:max文字以内で入力してください。',
            'not_regex' => ':attributeに使用できない文字（改行・制御文字）が含まれています。',
            'regex' => ':attributeの形式が正しくありません。',
            'enum' => ':attributeを選択肢から選んでください。',
            'in' => ':attributeを選択肢から選んでください。',
        ];

        $validator = Validator::make(
            $request->all(),
            [
                'name' => ['required', 'string', 'max:100', 'not_regex:/\p{Cc}/u'],
                'excel_name' => ['nullable', 'string', 'max:255', 'not_regex:/\p{Cc}/u'],
                ...$this->extraRules(),
            ],
            $messages,
            ['name' => '名前', 'excel_name' => 'Excel用名称', ...$this->extraAttributes()],
        );

        $validator->after(function (ValidatorInstance $v) use ($request): void {
            if ($v->errors()->has('name')) {
                return;
            }
            $normalized = NameNormalizer::normalize((string) $request->input('name'));
            if ($normalized === '') {
                $v->errors()->add('name', '名前を入力してください。');
            } elseif (mb_strlen($normalized) > 255) {
                $v->errors()->add('name', '名前が長すぎます。');
            }
        });

        $fillable = $this->newRecord()->getFillable();

        return Arr::only($validator->validate(), $fillable);
    }

    /** 重複候補があり、まだその名前で確認されていなければフォームへ戻す。 */
    protected function duplicateResponse(Request $request, string $name, ?Model $current): ?RedirectResponse
    {
        $normalized = NameNormalizer::normalize($name);

        $duplicates = $this->ownedQuery($request)
            ->sameNameAs($name)
            ->when($current !== null, fn (Builder $q) => $q->whereKeyNot($current->getKey()))
            ->orderBy('id')
            ->get();

        if ($duplicates->isEmpty() || $request->input('confirm_duplicate') === $normalized) {
            return null;
        }

        return back()
            ->withInput($request->except('confirm_duplicate'))
            ->with('duplicate_key', $normalized)
            ->with('duplicate_candidates', $duplicates->map(fn (Model $d): array => [
                'name' => $d->name,
                'archived' => $d->isArchived(),
                'edit_url' => route($this->routePrefix().'.edit', $d),
            ])->all())
            ->withErrors(['name' => "同じ名前（表記ゆれを含む）の{$this->label()}が既に登録されています。下の候補を確認してください。"]);
    }

    private function searchTerm(Request $request): string
    {
        $term = $request->query('q');

        return is_string($term) ? mb_substr($term, 0, 100) : '';
    }

    /** @param array<string, mixed> $data */
    protected function viewData(array $data): array
    {
        return [
            'prefix' => $this->routePrefix(),
            'label' => $this->label(),
            ...$data,
        ];
    }
}
