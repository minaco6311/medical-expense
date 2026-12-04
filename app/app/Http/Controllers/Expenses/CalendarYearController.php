<?php

namespace App\Http\Controllers\Expenses;

use App\Enums\ExpenseStatus;
use App\Models\CalendarYear;
use App\Models\MedicalExpense;
use App\Services\Expenses\ExpenseRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 年度の登録と「申告済み」の設定・解除（年単位の操作）。
 * 申告済みの年度の記録は、変更・削除・復元のときに確認が必須になる（ExpenseRecorder）。
 */
final class CalendarYearController
{
    public function __construct(private readonly ExpenseRecorder $recorder) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', CalendarYear::class);
        $user = $request->user();

        $years = CalendarYear::query()->ownedBy($user)->orderByDesc('year')->get();

        $summaries = $years->mapWithKeys(function (CalendarYear $year) use ($user): array {
            $base = fn () => MedicalExpense::query()->ownedBy($user)
                ->where('paid_on', '>=', sprintf('%04d-01-01', $year->year))
                ->where('paid_on', '<=', sprintf('%04d-12-31', $year->year));

            return [$year->year => [
                'count' => $base()->count(),
                'drafts' => $base()->where('status', ExpenseStatus::Draft->value)->count(),
            ]];
        });

        return view('years.index', ['years' => $years, 'summaries' => $summaries]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', CalendarYear::class);

        $data = $request->validate(
            ['year' => ['required', 'integer', 'between:'.CalendarYear::FIRST_SUPPORTED_YEAR.','.CalendarYear::LAST_SUPPORTED_YEAR]],
            ['required' => '年を入力してください。', 'integer' => '年は整数で入力してください。', 'between' => '年は:min〜:maxの範囲で入力してください。'],
        );

        $year = $request->user()->calendarYears()->firstOrCreate(['year' => (int) $data['year']]);

        return redirect()->route('years.index')->with('status', $year->wasRecentlyCreated
            ? "{$year->year}年を登録しました。"
            : "{$year->year}年は既に登録されています。");
    }

    public function file(Request $request, string $year): RedirectResponse
    {
        $model = $this->findOwned($request, $year, 'update');

        $drafts = DB::transaction(function () use ($request, $model): int {
            $this->recorder->lockOwner($request->user());

            $count = MedicalExpense::query()->ownedBy($request->user())
                ->where('paid_on', '>=', sprintf('%04d-01-01', $model->year))
                ->where('paid_on', '<=', sprintf('%04d-12-31', $model->year))
                ->where('status', ExpenseStatus::Draft->value)
                ->count();

            if ($count === 0 || $request->boolean('confirm.drafts')) {
                $model->refresh()->markFiled();
                return 0;
            }

            return $count;
        });

        if ($drafts > 0) {
            return back()->with('confirmations', [
                'drafts' => "{$model->year}年には下書きが{$drafts}件残っています。下書きのまま申告済みにする場合は確認にチェックしてください。",
            ]);
        }

        return redirect()->route('years.index')->with('status', "{$model->year}年を申告済みにしました。");
    }

    public function reopen(Request $request, string $year): RedirectResponse
    {
        $model = $this->findOwned($request, $year, 'update');

        if (! $request->boolean('confirm.reopen')) {
            return back()->with('confirmations', [
                'reopen' => "{$model->year}年の申告済みを解除します。解除する場合は確認にチェックしてください。",
            ]);
        }

        DB::transaction(function () use ($request, $model): void {
            $this->recorder->lockOwner($request->user());
            $model->refresh()->reopen();
        });

        return redirect()->route('years.index')->with('status', "{$model->year}年の申告済みを解除しました。");
    }

    /** {year} は西暦。他の所有者の年度・未登録の年は 404。 */
    private function findOwned(Request $request, string $year, string $ability): CalendarYear
    {
        $model = CalendarYear::query()->ownedBy($request->user())->where('year', (int) $year)->firstOrFail();
        Gate::authorize($ability, $model);

        return $model;
    }
}
