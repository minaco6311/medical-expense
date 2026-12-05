<?php

namespace App\Http\Controllers\Exports;

use App\Models\CalendarYear;
use App\Models\ExcelExport;
use App\Services\Exports\ExcelExportChanged;
use App\Services\Exports\ExcelExportException;
use App\Services\Exports\MedicalTaxExportPlanner;
use App\Services\Exports\MedicalTaxWorkbook;
use App\Services\Expenses\ExpenseRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** 医療費控除の明細書（原本準拠 Excel）の事前確認とダウンロード。 */
final class MedicalTaxExportController
{
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function __construct(
        private readonly MedicalTaxExportPlanner $planner,
        private readonly MedicalTaxWorkbook $workbook,
        private readonly ExpenseRecorder $recorder,
    ) {}

    public function show(Request $request): View
    {
        $owner = $request->user();
        $plan = $this->planner->plan($owner, $this->year($request->query('year')), $this->mode($request->query('mode')));

        $templateError = null;
        try {
            $this->workbook->assertTemplate();
        } catch (ExcelExportException $e) {
            $templateError = $e->getMessage();
        }

        return view('summary.export', [
            'plan' => $plan,
            'modes' => MedicalTaxExportPlanner::MODES,
            'templateError' => $templateError,
            'history' => ExcelExport::query()->where('owner_id', $owner->getKey())->orderByDesc('exported_at')->orderByDesc('id')->limit(5)->get(),
        ]);
    }

    public function download(Request $request): Response|RedirectResponse
    {
        $owner = $request->user();
        $year = $this->year($request->input('year'));
        $mode = $this->mode($request->input('mode'));
        $back = fn (string $message): RedirectResponse => redirect()
            ->route('summary.export', ['year' => $year, 'mode' => $mode])
            ->withErrors(['export' => $message]);

        if ($request->input('confirm') !== '1') {
            return $back('確定済みの記録だけを出力することを確認してください。');
        }

        try {
            $bytes = DB::transaction(function () use ($owner, $year, $mode, $request): string {
                // 所有者行を最初にロックし、記録・補填の保存と直列化する。以降の内容はロック内で読み直す。
                $this->recorder->lockOwner($owner);
                $plan = $this->planner->plan($owner, $year, $mode);

                $fingerprint = $request->input('fingerprint');
                if (! is_string($fingerprint) || ! hash_equals($plan['fingerprint'], $fingerprint)) {
                    throw new ExcelExportChanged('プレビュー後に記録または補填が変更されました。内容を確認し直してください。');
                }
                if ($plan['stops'] !== []) {
                    throw new ExcelExportException('出力を止める項目が残っています。');
                }

                $bytes = $this->workbook->render($plan['rows']);

                ExcelExport::query()->forceCreate([
                    'owner_id' => $owner->getKey(),
                    'target_year' => $year,
                    'mode' => $plan['mode'],
                    'row_count' => count($plan['rows']),
                    'exported_at' => now(),
                ]);

                return $bytes;
            });
        } catch (ExcelExportException $e) {
            return $back($e->getMessage());
        }

        return response($bytes, 200, [
            'Content-Type' => self::XLSX,
            'Content-Disposition' => 'attachment; filename="medical-expense-'.$year.'-'.$mode.'.xlsx"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function year(mixed $value): int
    {
        return is_string($value) && ctype_digit($value)
            && (int) $value >= CalendarYear::FIRST_SUPPORTED_YEAR && (int) $value <= CalendarYear::LAST_SUPPORTED_YEAR
            ? (int) $value
            : (int) now()->year;
    }

    private function mode(mixed $value): string
    {
        return is_string($value) && array_key_exists($value, MedicalTaxExportPlanner::MODES) ? $value : 'summary';
    }
}
