<?php

namespace App\Http\Controllers\Expenses;

use App\Enums\ExpenseKind;
use App\Enums\ExpenseStatus;
use App\Models\CalendarYear;
use App\Models\FamilyMember;
use App\Models\MedicalExpense;
use App\Models\MedicalProvider;
use App\Models\User;
use App\Services\Expenses\ConfirmationRequired;
use App\Services\Expenses\ExpenseFormValidator;
use App\Services\Expenses\ExpenseRecorder;
use App\Services\Expenses\ExpenseSearch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * 医療費・交通費の取得・作成・編集・ゴミ箱・復元・確定削除。
 *
 * - すべての取得は ownedBy(ログインユーザー) で始める。他の所有者の ID は存在しない ID と同じ 404。
 * - 書き込みは ExpenseRecorder（所有者行ロック付きトランザクション）に任せる。
 * - 確認が必要な操作は confirm[キー]=1 が無いと実行せず、画面に確認項目を出して戻す。
 */
final class MedicalExpenseController
{
    public function __construct(
        private readonly ExpenseRecorder $recorder,
        private readonly ExpenseFormValidator $formValidator,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', MedicalExpense::class);
        $user = $request->user();

        $search = ExpenseSearch::fromRequest($request);

        return view('expenses.index', [
            'search' => $search,
            'expenses' => $search->query()->paginate(ExpenseSearch::PER_PAGE)->withQueryString(),
            'totals' => $search->totals(),
            'members' => FamilyMember::query()->ownedBy($user)->searchName(null)->get(),
            'providers' => MedicalProvider::query()->ownedBy($user)->searchName(null)->get(),
            'filedYears' => $this->filedYears($user),
            'trashedCount' => MedicalExpense::onlyTrashed()->ownedBy($user)->count(),
        ]);
    }

    public function trash(Request $request): View
    {
        Gate::authorize('viewAny', MedicalExpense::class);
        $user = $request->user();

        $search = ExpenseSearch::fromRequest($request, onlyTrashed: true);

        return view('expenses.trash', [
            'search' => $search,
            'expenses' => $search->query()->paginate(ExpenseSearch::PER_PAGE)->withQueryString(),
            'filedYears' => $this->filedYears($user),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', MedicalExpense::class);

        $requestedKind = $request->query('kind');
        $kind = (is_string($requestedKind) ? ExpenseKind::tryFrom($requestedKind) : null) ?? ExpenseKind::Medical;
        $expense = new MedicalExpense(['kind' => $kind->value, 'status' => ExpenseStatus::Draft->value]);

        return view('expenses.form', $this->formData($request->user(), $expense, (string) Str::uuid()));
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', MedicalExpense::class);
        $user = $request->user();

        $request->validate(['request_id' => ['nullable', 'uuid']], ['uuid' => '送信情報が正しくありません。もう一度開き直してください。']);

        $attributes = $this->formValidator->validate($request->all(), $user);

        try {
            [$expense, $created] = $this->recorder->create(
                $user,
                $attributes,
                $request->filled('request_id') ? strtolower((string) $request->input('request_id')) : null,
                $this->confirmed($request),
            );
        } catch (ConfirmationRequired $e) {
            return $this->needsConfirmation($request, $e);
        }

        if (! $created) {
            return redirect()->route('expenses.edit', $expense)
                ->with('status', 'この内容は既に登録されています（二重送信を防ぎました）。');
        }

        return redirect()->route('expenses.index')
            ->with('status', $this->label($expense).'を'.($expense->isDraft() ? '下書きとして' : '').'登録しました。');
    }

    public function edit(Request $request, string $expense): View
    {
        $model = $this->findOwned($request, $expense, 'view');
        $model->load('receipt');

        return view('expenses.form', $this->formData($request->user(), $model, null));
    }

    public function show(Request $request, string $expense): View
    {
        $model = $this->findOwned($request, $expense, 'view');
        $model->load(['familyMember', 'medicalProvider', 'receipt']);

        return view('expenses.show', ['expense' => $model, 'filedYears' => $this->filedYears($request->user())]);
    }

    public function update(Request $request, string $expense): RedirectResponse
    {
        $model = $this->findOwned($request, $expense, 'update');
        $user = $request->user();

        $attributes = $this->formValidator->validate($request->all(), $user, $model);

        try {
            $saved = $this->recorder->update($user, $model, $attributes, $this->confirmed($request));
        } catch (ConfirmationRequired $e) {
            return $this->needsConfirmation($request, $e);
        }

        return redirect()->route('expenses.edit', $saved)
            ->with('status', $this->label($saved).'を更新しました。');
    }

    public function destroy(Request $request, string $expense): RedirectResponse
    {
        $model = $this->findOwned($request, $expense, 'delete');

        try {
            $this->recorder->trash($request->user(), $model, $this->confirmed($request));
        } catch (ConfirmationRequired $e) {
            return $this->needsConfirmation($request, $e);
        }

        return redirect()->route('expenses.index')
            ->with('status', $this->label($model).'をゴミ箱へ移しました。ゴミ箱から復元できます。');
    }

    public function restore(Request $request, string $expense): RedirectResponse
    {
        $model = $this->findOwned($request, $expense, 'restore', trashed: true);

        try {
            $restored = $this->recorder->restore($request->user(), $model, $this->confirmed($request));
        } catch (ConfirmationRequired $e) {
            return $this->needsConfirmation($request, $e);
        }

        return redirect()->route('expenses.edit', $restored)
            ->with('status', $this->label($restored).'をゴミ箱から復元しました。');
    }

    public function forceDestroy(Request $request, string $expense): RedirectResponse
    {
        $model = $this->findOwned($request, $expense, 'forceDelete', trashed: true);

        try {
            $this->recorder->forceDelete($request->user(), $model, $this->confirmed($request));
        } catch (ConfirmationRequired $e) {
            return $this->needsConfirmation($request, $e);
        }

        return redirect()->route('expenses.trash')
            ->with('status', $this->label($model).'を完全に削除しました。');
    }

    /** 他の所有者の ID・存在しない ID はどちらも 404。 */
    private function findOwned(Request $request, string $id, string $ability, bool $trashed = false): MedicalExpense
    {
        $query = $trashed ? MedicalExpense::onlyTrashed() : MedicalExpense::query();
        $model = $query->ownedBy($request->user())->whereKey((int) $id)->firstOrFail();
        Gate::authorize($ability, $model);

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

    private function needsConfirmation(Request $request, ConfirmationRequired $e): RedirectResponse
    {
        return back()
            ->withInput($request->except(['confirm', '_token', '_method']))
            ->with('confirmations', $e->messages);
    }

    /** @return list<int> 申告済みの年度 */
    private function filedYears(User $user): array
    {
        return CalendarYear::query()->ownedBy($user)->whereNotNull('filed_at')->orderBy('year')->pluck('year')->all();
    }

    private function label(MedicalExpense $expense): string
    {
        return $expense->kind->label();
    }

    /** @return array<string, mixed> */
    private function formData(User $user, MedicalExpense $expense, ?string $requestId): array
    {
        return [
            'expense' => $expense,
            'requestId' => $requestId,
            'filedYears' => $this->filedYears($user),
        ];
    }
}
