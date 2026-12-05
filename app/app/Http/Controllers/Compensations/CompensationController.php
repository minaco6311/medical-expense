<?php

namespace App\Http\Controllers\Compensations;

use App\Enums\CompensationKind;
use App\Enums\ExpenseStatus;
use App\Models\CalendarYear;
use App\Models\Compensation;
use App\Models\CompensationAllocation;
use App\Models\MedicalExpense;
use App\Models\User;
use App\Services\Compensations\CompensationRecorder;
use App\Services\Compensations\CompensationReport;
use App\Services\Expenses\ConfirmationRequired;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use JsonException;

/**
 * 補填（給付）の検討・登録・修正・削除と、記録への配賦入力。
 *
 * - 取得は必ず ownedBy(ログインユーザー) から。他の所有者の ID は存在しない ID と同じ 404。
 * - 書き込みは CompensationRecorder（所有者行ロック付きトランザクション）に任せる。
 * - 申告済み年度などの確認は confirm[キー]=1 が無いと実行せず、画面に確認項目を出して戻す。
 */
final class CompensationController
{
    public function __construct(
        private readonly CompensationRecorder $recorder,
        private readonly CompensationReport $report,
    ) {}

    /** 検討画面: 年ごとの給付・記録別の実額/配賦/適用額/超過/未配賦と出力ブロックの理由。 */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Compensation::class);
        $user = $request->user();

        $years = $this->knownYears($user);
        $year = $this->selectedYear($request, $years[0] ?? (int) now()->year);

        return view('compensations.index', [
            'report' => $this->report->forYear($user, $year),
            'years' => $years,
            'year' => $year,
            'filedYears' => $this->filedYears($user),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Compensation::class);

        $compensation = new Compensation([
            'target_year' => $this->selectedYear($request, (int) now()->year),
            'kind' => CompensationKind::Actual->value,
        ]);

        return view('compensations.form', ['compensation' => $compensation, 'filedYears' => $this->filedYears($request->user())]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Compensation::class);
        $user = $request->user();

        try {
            $compensation = $this->recorder->create($user, $this->validated($request), $this->confirmed($request));
        } catch (ConfirmationRequired $e) {
            return $this->needsConfirmation($request, $e);
        }

        return redirect()->route('compensations.allocations.edit', $compensation)
            ->with('status', '給付を登録しました。続けて記録への配賦を入力してください（自動では配賦されません）。');
    }

    public function edit(Request $request, string $compensation): View
    {
        $model = $this->findOwned($request, $compensation, 'view');

        return view('compensations.form', ['compensation' => $model, 'filedYears' => $this->filedYears($request->user())]);
    }

    public function update(Request $request, string $compensation): RedirectResponse
    {
        $model = $this->findOwned($request, $compensation, 'update');

        try {
            $saved = $this->recorder->update($request->user(), $model, $this->validated($request), $this->confirmed($request));
        } catch (ConfirmationRequired $e) {
            return $this->needsConfirmation($request, $e);
        }

        return redirect()->route('compensations.index', ['year' => $saved->target_year])->with('status', '給付を更新しました。');
    }

    public function destroy(Request $request, string $compensation): RedirectResponse
    {
        $model = $this->findOwned($request, $compensation, 'delete');

        try {
            $this->recorder->delete($request->user(), $model, $this->confirmed($request));
        } catch (ConfirmationRequired $e) {
            return $this->needsConfirmation($request, $e);
        }

        return redirect()->route('compensations.index', ['year' => $model->target_year])
            ->with('status', '給付を削除しました（配賦も解除されました）。');
    }

    /** 配賦入力画面。 */
    public function allocations(Request $request, string $compensation): View
    {
        $model = $this->findOwned($request, $compensation, 'view');
        $user = $request->user();

        $candidates = MedicalExpense::query()->ownedBy($user)
            ->with(['familyMember', 'medicalProvider'])
            ->where('status', ExpenseStatus::Confirmed->value)
            ->whereBetween('paid_on', [sprintf('%04d-01-01', $model->target_year), sprintf('%04d-12-31', $model->target_year)])
            ->orderBy('paid_on')->orderBy('id')
            ->get();

        $mine = CompensationAllocation::query()->ownedBy($user)->where('compensation_id', $model->getKey())->pluck('amount', 'medical_expense_id');
        $others = CompensationAllocation::query()->ownedBy($user)
            ->where('compensation_id', '!=', $model->getKey())
            ->whereIn('medical_expense_id', $candidates->modelKeys())
            ->selectRaw('medical_expense_id, SUM(amount) as total')
            ->groupBy('medical_expense_id')
            ->pluck('total', 'medical_expense_id');

        $candidateIds = array_flip($candidates->filter(fn (MedicalExpense $expense) =>
            ! $expense->excluded && $expense->eligible_amount > 0)->modelKeys());
        $stale = $mine->reject(fn ($amount, $expenseId): bool => isset($candidateIds[$expenseId]));

        return view('compensations.allocations', [
            'compensation' => $model,
            'candidates' => $candidates,
            'mine' => $mine,
            'others' => $others,
            'stale' => $stale,
            'filedYears' => $this->filedYears($user),
        ]);
    }

    public function allocate(Request $request, string $compensation): RedirectResponse
    {
        $model = $this->findOwned($request, $compensation, 'update');

        $packed = $request->input('allocations_json');
        if ($packed !== null) {
            try {
                $input = is_string($packed) ? json_decode($packed, true, flags: JSON_THROW_ON_ERROR) : null;
            } catch (JsonException) {
                $input = null;
            }
            if (! is_array($input)) {
                throw ValidationException::withMessages(['allocations' => '配賦の入力を読み取れませんでした。']);
            }
            $request->merge(['allocations' => $input, 'allocations_json' => null]);
        }

        $data = $request->validate([
            'allocation_complete' => ['accepted'],
            'allocations' => ['sometimes', 'array'],
        ], ['allocation_complete.accepted' => '配賦の入力が途中で途切れました。画面を読み直してから再送信してください。']);
        $rows = [];
        foreach ($data['allocations'] ?? [] as $expenseId => $amount) {
            $rows[] = ['expense_id' => $expenseId, 'amount' => $amount ?? 0];
        }

        try {
            $this->recorder->allocate($request->user(), $model, $rows, $this->confirmed($request));
        } catch (ConfirmationRequired $e) {
            return $this->needsConfirmation($request, $e);
        }

        return redirect()->route('compensations.index', ['year' => $model->target_year])->with('status', '配賦を更新しました。');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'target_year' => ['required', 'integer', 'between:'.CalendarYear::FIRST_SUPPORTED_YEAR.','.CalendarYear::LAST_SUPPORTED_YEAR],
            'kind' => ['required', Rule::in(array_keys(CompensationKind::options()))],
            'amount' => ['required', 'integer', 'between:0,'.CompensationRecorder::MAX_AMOUNT],
            'notes' => ['nullable', 'string', 'max:'.CompensationRecorder::MAX_NOTES_LENGTH],
        ], [
            'target_year.required' => '対象年を入力してください。',
            'target_year.integer' => '対象年は西暦の整数で入力してください。',
            'target_year.between' => '対象年は'.CalendarYear::FIRST_SUPPORTED_YEAR.'〜'.CalendarYear::LAST_SUPPORTED_YEAR.'の西暦で入力してください。',
            'kind.required' => '種別（実額・見込額）を選んでください。',
            'kind.in' => '種別（実額・見込額）を選んでください。',
            'amount.required' => '金額を入力してください。',
            'amount.integer' => '金額は円の整数で入力してください。',
            'amount.between' => '金額は0円以上'.number_format(CompensationRecorder::MAX_AMOUNT).'円以下で入力してください。',
            'notes.max' => '備考は'.CompensationRecorder::MAX_NOTES_LENGTH.'文字以内で入力してください。',
        ]);
    }

    private function findOwned(Request $request, string $id, string $ability): Compensation
    {
        $model = Compensation::query()->ownedBy($request->user())->whereKey((int) $id)->firstOrFail();
        Gate::authorize($ability, $model);

        return $model;
    }

    /** @return list<string> */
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

    /** @return list<int> 給付がある年度・登録済みの年度（新しい順） */
    private function knownYears(User $user): array
    {
        $years = Compensation::query()->ownedBy($user)->distinct()->pluck('target_year')
            ->merge(CalendarYear::query()->ownedBy($user)->pluck('year'))
            ->merge(MedicalExpense::query()->ownedBy($user)->whereNotNull('paid_on')
                ->selectRaw('SUBSTR(paid_on, 1, 4) as paid_year')->distinct()->pluck('paid_year'))
            ->map(fn ($y): int => (int) $y)->unique()->sortDesc()->values();

        return $years->all();
    }

    private function selectedYear(Request $request, int $default): int
    {
        $requested = $request->query('year');
        $year = is_string($requested) && ctype_digit($requested) ? (int) $requested : $default;

        return $year >= CalendarYear::FIRST_SUPPORTED_YEAR && $year <= CalendarYear::LAST_SUPPORTED_YEAR
            ? $year
            : $default;
    }
}
