<?php

namespace App\Http\Controllers\Expenses;

use App\Enums\DraftState;
use App\Http\Requests\DraftTrashSelection;
use App\Models\CalendarYear;
use App\Models\FamilyMember;
use App\Models\ReceiptDraft;
use App\Services\Expenses\ConfirmationRequired;
use App\Services\Expenses\ExpenseRecorder;
use App\Services\Receipts\Drafts\BatchTooLarge;
use App\Services\Receipts\Drafts\ReceiptDraftReview;
use App\Services\Receipts\Drafts\ReceiptDraftService;
use App\Services\Receipts\InvalidReceiptImage;
use App\Services\Receipts\ReceiptImageProcessor;
use App\Services\Receipts\ReceiptStorageFailure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 領収書の撮影・一括取り込み（1 画像 1 下書き）と、OCR 候補の確認・修正・確定。
 * 他の所有者の下書き・存在しない下書きはどちらも同じ 404。候補は自動では確定せず、
 * 利用者が画像と見比べて「確認しました」にチェックして確定する。
 */
final class ReceiptDraftController
{
    public function __construct(
        private readonly ReceiptDraftService $drafts,
        private readonly ReceiptDraftReview $review,
        private readonly ReceiptImageProcessor $processor,
    ) {}

    /** 撮影・取り込みフォーム、未確認の下書き一覧（再開）。 */
    public function index(Request $request): View
    {
        $user = $request->user();
        $this->drafts->recoverStale($user);

        $base = ReceiptDraft::query()->ownedBy($user)->whereHas('medicalExpense');

        return view('drafts.index', [
            'operationId' => ReceiptDraftService::newOperationId(),
            'batchMax' => $this->drafts->batchMax(),
            'maxBytes' => $this->processor->maxBytesLabel(),
            'filedYears' => CalendarYear::query()->ownedBy($user)->whereNotNull('filed_at')->pluck('year')->all(),
            'unconfirmedCount' => (clone $base)->whereHas('medicalExpense', fn ($q) => $q->where('status', 'draft'))->count(),
            'drafts' => (clone $base)->with('medicalExpense.receipt')
                ->whereHas('medicalExpense', fn ($q) => $q->where('status', 'draft'))
                ->orderByDesc('id')->paginate(DraftTrashSelection::LIMIT),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(
            ['operation_id' => ['required', 'uuid']],
            ['operation_id.required' => '送信情報が正しくありません。もう一度開き直してください。', 'operation_id.uuid' => '送信情報が正しくありません。もう一度開き直してください。'],
        );

        $files = $request->file('images', []);
        $files = is_array($files) ? array_values($files) : [$files];
        $files = array_values(array_filter($files, fn ($f) => $f !== null));
        if ($files === []) {
            return back()->withErrors(['images' => '画像を選んでください。']);
        }

        try {
            $results = $this->drafts->registerBatch($request->user(), (string) $request->input('operation_id'), $files);
        } catch (BatchTooLarge $e) {
            return back()->withErrors(['images' => $e->getMessage()]);
        }

        // 画面に出すのは画像の通し番号・状態・エラー理由だけ（ファイル名や本文は載せない）。
        $summary = array_map(fn (array $r): array => [
            'number' => $r['ordinal'] + 1,
            'draft_id' => $r['draft']?->getKey(),
            'state' => $r['draft']?->state->label(),
            'pending' => $r['draft']?->state === DraftState::Pending,
            'failed' => $r['draft'] !== null && $r['draft']->state === DraftState::Failed,
            'reason' => $r['draft']?->failureMessage(),
            'error' => $r['error'],
            'created' => $r['created'],
        ], $results);

        return redirect()->route('drafts.index')->with('batch_results', $summary);
    }

    public function run(Request $request, string $draft): JsonResponse
    {
        $model = $this->findOwned($request, $draft);
        $result = $this->drafts->process($request->user(), $model);

        return response()->json([
            'state' => $result->state->value,
            'label' => $result->state->label(),
            'found' => $result->state === DraftState::Completed
                ? count(array_filter(array_intersect_key($result->candidates ?? [], array_flip(['provider', 'patient', 'date', 'amount', 'category']))))
                : null,
            'reason' => $result->failureMessage(),
        ]);
    }

    public function show(Request $request, string $draft): View
    {
        $user = $request->user();
        $model = $this->findOwned($request, $draft);
        $expense = $model->medicalExpense;

        $suggestions = $this->review->suggestions($user, $model, $expense);
        $newProvider = $request->session()->get('ocr_new_provider');
        $providerId = ($newProvider['draft_id'] ?? null) === $model->getKey() ? $newProvider['provider_id'] : null;
        $effective = [
            'family_member_id' => $expense->family_member_id ?? $suggestions['prefill']['family_member_id'],
            'medical_provider_id' => $expense->medical_provider_id ?? $providerId ?? $suggestions['prefill']['medical_provider_id'],
            'paid_on' => $expense->paid_on?->format('Y-m-d') ?? $suggestions['prefill']['paid_on'],
            'paid_amount' => $expense->paid_amount ?? $suggestions['prefill']['paid_amount'],
        ];

        return view('drafts.show', [
            'draft' => $model,
            'expense' => $expense,
            'receipt' => $expense->receipt,
            'suggestions' => $suggestions,
            'effective' => $effective,
            'duplicates' => $expense->isDraft() ? $this->review->duplicates($user, $expense, $effective) : [],
            'maxBytes' => $this->processor->maxBytesLabel(),
        ]);
    }

    public function replace(Request $request, string $draft): RedirectResponse
    {
        $model = $this->findOwned($request, $draft);
        if (! $model->medicalExpense->isDraft()) {
            return redirect()->route('expenses.show', $model->medicalExpense);
        }

        $file = $request->file('receipt');
        if (! $file instanceof UploadedFile) {
            return back()->withErrors(['receipt' => '画像を選んでください。']);
        }

        try {
            $this->drafts->replaceImage($request->user(), $model, $file, $this->confirmed($request));
        } catch (InvalidReceiptImage|ReceiptStorageFailure $e) {
            return back()->withErrors(['receipt' => $e->getMessage()]);
        } catch (ConfirmationRequired $e) {
            return redirect()->route('drafts.show', $model)
                ->with('replace_confirmations', $e->messages)
                ->withErrors(['receipt' => '申告済みの年度の記録です。確認にチェックしてからもう一度送信してください。']);
        }

        return redirect()->route('drafts.show', $model)->with('status', '画像を差し替えて、読み取りをやり直しました。');
    }

    public function retry(Request $request, string $draft): RedirectResponse
    {
        $model = $this->findOwned($request, $draft);
        if (! $model->medicalExpense->isDraft()) {
            return redirect()->route('expenses.show', $model->medicalExpense);
        }

        $result = $this->drafts->retry($request->user(), $model);

        return redirect()->route('drafts.show', $model)->with('status', '読み取りをやり直しました（'.$result->state->label().'）。');
    }

    /** 修正した内容を下書きとして保存、または明示的に確認して確定する。 */
    public function confirm(Request $request, string $draft): RedirectResponse
    {
        $user = $request->user();
        $model = $this->findOwned($request, $draft);
        if (! $model->medicalExpense->isDraft()) {
            return redirect()->route('expenses.show', $model->medicalExpense);
        }

        $final = $request->input('action') === 'confirm';
        if ($final && ! $request->boolean('reviewed')) {
            return $this->backWithInput($request, $model)->withErrors(['reviewed' => $model->medicalExpense->receipt
                ? '画像と見比べて内容を確認したことにチェックしてください（確認するまで確定しません）。'
                : '記録の内容を確認したことにチェックしてください（確認するまで確定しません）。']);
        }

        try {
            $expense = $this->review->save($user, $model, $request->all(), $this->confirmed($request), $final);
        } catch (ConfirmationRequired $e) {
            return $this->backWithInput($request, $model)->with('confirmations', $e->messages);
        }

        $created = $this->review->createdProvider;
        $providerNote = $created !== null ? sprintf('医療機関「%s」を新しく登録しました。', $created->name) : '';

        if (! $final) {
            return redirect()->route('drafts.show', $model)->with('status', $providerNote.'下書きとして保存しました（まだ確定していません）。');
        }

        $member = FamilyMember::query()->ownedBy($user)->whereKey($expense->family_member_id)->first();

        return redirect()->route('drafts.index')->with('status', $providerNote.sprintf(
            '%s の医療費 %s 円を登録しました。続けて撮影できます。',
            $member?->name ?? '家族',
            number_format((int) $expense->paid_amount),
        ));
    }

    public function destroy(Request $request, string $draft, ExpenseRecorder $recorder): RedirectResponse
    {
        $model = $this->findOwned($request, $draft);
        $expense = $model->medicalExpense;
        abort_unless($expense->isDraft(), 404);
        Gate::authorize('delete', $expense);

        $confirmed = $this->confirmed($request);
        if (! in_array('trash_draft', $confirmed, true)) {
            return to_route('drafts.index')->with('trash_draft_id', $model->id)
                ->withErrors(['trash_draft' => '下書きをゴミ箱へ移すには確認欄にチェックしてください。']);
        }

        try {
            $recorder->trash($request->user(), $expense, $confirmed, draftOnly: true);
        } catch (ConfirmationRequired $e) {
            return to_route('drafts.index')->with('trash_draft_id', $model->id)
                ->withErrors(['trash_draft' => $e->messages['filed_year']]);
        }

        return to_route('drafts.index')->with('status', '下書きをゴミ箱へ移しました。ゴミ箱から復元できます。');
    }

    public function confirmTrashSelection(DraftTrashSelection $request): View
    {
        return $this->trashConfirmationView($request, $this->selectedDrafts($request));
    }

    public function trashSelection(DraftTrashSelection $request, ExpenseRecorder $recorder): View|RedirectResponse
    {
        $drafts = $this->selectedDrafts($request);
        $confirmed = $this->confirmed($request);
        if (! in_array('trash_drafts', $confirmed, true)) {
            return $this->trashConfirmationView($request, $drafts, '確認欄にチェックしてください。');
        }

        try {
            $recorder->trashRecords($request->user(), $drafts->pluck('medical_expense_id')->all(), $confirmed, draftOnly: true);
        } catch (ConfirmationRequired $e) {
            return $this->trashConfirmationView($request, $drafts, $e->messages['filed_year']);
        }

        return to_route('drafts.index')->withFragment('pending-heading')
            ->with('draft_trash_status', $drafts->count().'件の下書きをゴミ箱へ移しました。ゴミ箱から復元できます。');
    }

    /** @return Collection<int, ReceiptDraft> */
    private function selectedDrafts(DraftTrashSelection $request): Collection
    {
        $ids = $request->validated('draft_ids');
        $user = $request->user();
        $drafts = ReceiptDraft::query()->ownedBy($user)->whereKey($ids)
            ->whereHas('medicalExpense', fn ($query) => $query->ownedBy($user)->where('status', 'draft'))
            ->with('medicalExpense.receipt')->orderByDesc('id')->get();
        abort_unless($drafts->count() === count($ids), 404);

        foreach ($drafts as $draft) {
            Gate::authorize('delete', $draft->medicalExpense);
        }

        return $drafts;
    }

    /** @param Collection<int, ReceiptDraft> $drafts */
    private function trashConfirmationView(DraftTrashSelection $request, Collection $drafts, ?string $error = null): View
    {
        $years = $drafts->map(fn (ReceiptDraft $draft) => $draft->medicalExpense->year())->filter()->unique();
        $filedYears = CalendarYear::query()->ownedBy($request->user())
            ->whereIn('year', $years)->whereNotNull('filed_at')->orderBy('year')->pluck('year')->all();

        return view('drafts.trash-confirm', compact('drafts', 'filedYears', 'error'));
    }

    private function findOwned(Request $request, string $id): ReceiptDraft
    {
        $model = ReceiptDraft::query()->ownedBy($request->user())
            ->with('medicalExpense.receipt')->whereKey((int) $id)->firstOrFail();
        abort_if($model->medicalExpense === null, 404);

        return $model;
    }

    /** @return list<string> チェックされた確認キー */
    private function confirmed(Request $request): array
    {
        $confirm = $request->input('confirm', []);

        return is_array($confirm)
            ? array_values(array_map('strval', array_keys(array_filter($confirm, fn ($v) => in_array($v, ['1', 1, true, 'on'], true)))))
            : [];
    }

    private function backWithInput(Request $request, ReceiptDraft $draft): RedirectResponse
    {
        return redirect()->route('drafts.show', $draft)
            ->withInput($request->except(['confirm', 'reviewed', '_token']));
    }
}
