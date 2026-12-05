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
        $year = CalendarYear::selected($request->query('year'));

        $data = $this->summary->summarize($owner, $year);
        $recent = MedicalExpense::query()->ownedBy($owner)->with(['familyMember', 'medicalProvider'])
            ->where(function ($query) use ($year): void {
                $query->whereBetween('paid_on', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)])
                    ->orWhere(fn ($undated) => $undated->where('status', 'draft')->whereNull('paid_on'));
            })
            ->orderByDesc('id')->limit(5)->get();

        return view('home', [
            'year' => $year,
            'years' => CalendarYear::options($owner, $year),
            'summary' => $data,
            'unconfirmed' => $this->summary->unconfirmed($owner, $year),
            'recent' => $recent,
        ]);
    }

    public function index(Request $request): View
    {
        $owner = $request->user();
        $year = CalendarYear::selected($request->query('year'));

        return view('summary.index', [
            'year' => $year,
            'years' => CalendarYear::options($owner, $year),
            'summary' => $this->summary->summarize($owner, $year, $request->query()),
            'members' => FamilyMember::query()->ownedBy($owner)->orderBy('id')->get(),
            'providers' => MedicalProvider::query()->ownedBy($owner)->orderBy('id')->get(),
        ]);
    }
}
