<?php

namespace App\Http\Controllers\Masters;

use App\Enums\MedicalProviderType;
use App\Models\MedicalProvider;
use App\Models\ReceiptDraft;
use App\Services\Expenses\ExpenseRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class MedicalProviderController extends MasterRecordController
{
    public function create(Request $request): View
    {
        if (! $request->filled('receipt_draft')) {
            return parent::create($request);
        }

        $draft = $this->receiptDraft($request);
        $record = $this->newRecord();
        $candidates = $draft->candidatesFor($draft->medicalExpense->receipt);
        $record->name = mb_substr((string) ($candidates['provider'][0] ?? ''), 0, 100);

        return view('masters.form', $this->viewData(['record' => $record, 'receiptDraft' => $draft]));
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->filled('receipt_draft')) {
            $this->receiptDraft($request);
        }

        return parent::store($request);
    }

    protected function afterStore(Request $request, Model $record): RedirectResponse
    {
        if (! $request->filled('receipt_draft')) {
            return parent::afterStore($request, $record);
        }

        return redirect()->route('drafts.show', (int) $request->input('receipt_draft'))
            ->with('ocr_new_provider', ['draft_id' => (int) $request->input('receipt_draft'), 'provider_id' => $record->getKey()])
            ->with('status', '医療機関を登録しました。領収書の確認を続けてください。');
    }

    /**
     * 記録（ゴミ箱を含む）で使われていない医療機関だけを削除する。確認欄のチェックを必須にし、
     * 所有者ロック内で使用状況を数え直してから削除する（同時に記録が追加されても消さない）。
     */
    public function destroy(Request $request, string $record): RedirectResponse
    {
        $model = $this->findOwned($request, $record, 'delete');
        if (! $request->boolean('confirm_delete')) {
            return redirect()->route('medical-providers.edit', $model)
                ->withErrors(['confirm_delete' => '削除するには確認欄にチェックしてください。']);
        }

        $used = DB::transaction(function () use ($request, $model): int {
            app(ExpenseRecorder::class)->lockOwner($request->user());
            $used = $model->medicalExpenses()->withTrashed()->ownedBy($request->user())->count();
            if ($used === 0) {
                MedicalProvider::query()->ownedBy($request->user())->whereKey($model->getKey())->delete();
            }

            return $used;
        });

        if ($used > 0) {
            return redirect()->route('medical-providers.edit', $model)->withErrors(['confirm_delete' => sprintf(
                '「%s」は%d件の記録（ゴミ箱を含む）で使われているため削除できません。使わない場合はアーカイブしてください。',
                $model->name,
                $used,
            )]);
        }

        return redirect()->route('medical-providers.index')->with('status', "医療機関「{$model->name}」を削除しました。");
    }

    protected function ownedQuery(Request $request): Builder
    {
        return parent::ownedQuery($request)->withCount(['medicalExpenses as usage_count' => fn ($query) => $query->withTrashed()]);
    }

    private function receiptDraft(Request $request): ReceiptDraft
    {
        return ReceiptDraft::query()->ownedBy($request->user())
            ->whereKey($request->integer('receipt_draft'))
            ->whereHas('medicalExpense', fn ($q) => $q->ownedBy($request->user())->where('status', 'draft'))
            ->with('medicalExpense.receipt')->firstOrFail();
    }

    protected function modelClass(): string
    {
        return MedicalProvider::class;
    }

    protected function routePrefix(): string
    {
        return 'medical-providers';
    }

    protected function label(): string
    {
        return '医療機関';
    }

    protected function relation(User $owner): HasMany
    {
        return $owner->medicalProviders();
    }

    protected function newRecord(): Model
    {
        return new MedicalProvider(['type' => MedicalProviderType::Hospital]);
    }

    protected function extraRules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(array_keys(MedicalProviderType::options()))],
        ];
    }

    protected function extraAttributes(): array
    {
        return ['type' => '種別'];
    }

    /** @param MedicalProvider $record */
    protected function extraCandidateFields(Model $record): array
    {
        return [
            'type' => $record->type->value,
            'type_label' => $record->type->label(),
        ];
    }
}
