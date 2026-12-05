<?php

namespace App\Http\Controllers\Masters;

use App\Enums\MedicalProviderType;
use App\Models\MedicalProvider;
use App\Models\ReceiptDraft;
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
        if ($draft->medicalExpense->receipt && $draft->receipt_uuid === $draft->medicalExpense->receipt->uuid) {
            $record->name = mb_substr((string) ($draft->candidates['provider'][0] ?? ''), 0, 100);
        }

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
