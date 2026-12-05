<?php

namespace App\Http\Controllers;

use App\Models\CalendarYear;
use App\Models\FamilyMember;
use App\Models\MedicalExpense;
use App\Models\MedicalProvider;
use App\Models\User;
use App\Services\Reports\ExpenseSummary;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** ホームと集計画面。年は ?year= で選ぶ（未指定・不正は今年）。 */
final class SummaryController
{
    public function __construct(private readonly ExpenseSummary $summary) {}

    public function home(Request $request): View
    {
        $owner = $request->user();
        $year = $this->year($request);

        $data = $this->summary->summarize($owner, $year);
        $recent = MedicalExpense::query()->ownedBy($owner)->with(['familyMember', 'medicalProvider'])
            ->where(function ($query) use ($year): void {
                $query->whereBetween('paid_on', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)])
                    ->orWhere(fn ($undated) => $undated->where('status', 'draft')->whereNull('paid_on'));
            })
            ->orderByDesc('id')->limit(5)->get();

        return view('home', [
            'year' => $year,
            'years' => $this->years($owner, $year),
            'summary' => $data,
            'unconfirmed' => $this->summary->unconfirmed($owner, $year),
            'recent' => $recent,
        ]);
    }

    public function index(Request $request): View
    {
        $owner = $request->user();
        $year = $this->year($request);

        return view('summary.index', [
            'year' => $year,
            'years' => $this->years($owner, $year),
            'summary' => $this->summary->summarize($owner, $year, $request->query()),
            'members' => FamilyMember::query()->ownedBy($owner)->orderBy('id')->get(),
            'providers' => MedicalProvider::query()->ownedBy($owner)->orderBy('id')->get(),
        ]);
    }

    private function year(Request $request): int
    {
        $year = $request->query('year');

        return is_string($year) && ctype_digit($year)
            && (int) $year >= CalendarYear::FIRST_SUPPORTED_YEAR && (int) $year <= CalendarYear::LAST_SUPPORTED_YEAR
            ? (int) $year
            : (int) now()->year;
    }

    /** @return list<int> 選択肢: 登録済みの年度・記録のある年・選択中の年・今年（新しい順） */
    private function years(User $owner, int $selected): array
    {
        $years = CalendarYear::query()->ownedBy($owner)->pluck('year')->all();
        $years[] = $selected;
        $years[] = (int) now()->year;
        $years = array_merge(
            $years,
            $owner->compensations()->distinct()->pluck('target_year')->all(),
            MedicalExpense::query()->ownedBy($owner)->whereNotNull('paid_on')
                ->selectRaw('SUBSTR(paid_on, 1, 4) as paid_year')->distinct()->pluck('paid_year')
                ->map(fn ($paidYear): int => (int) $paidYear)->all(),
        );
        $years = array_unique($years);
        rsort($years);

        return array_values($years);
    }
}
