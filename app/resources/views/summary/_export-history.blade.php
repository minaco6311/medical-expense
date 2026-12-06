<section class="app-panel excel-step" id="excel-history" aria-labelledby="excel-history-heading">
    <h2 id="excel-history-heading">出力履歴</h2>
    @if ($history->isEmpty())
        <p>まだExcelの出力履歴はありません</p>
    @else
        <table class="excel-history-table" data-fit-table role="table" aria-labelledby="excel-history-heading">
            <thead role="rowgroup">
                <tr role="row">
                    <th scope="col" role="columnheader">出力日時</th>
                    <th scope="col" role="columnheader">対象年</th>
                    <th scope="col" role="columnheader">出力方式</th>
                    <th scope="col" role="columnheader">出力行数</th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                @foreach ($history as $h)
                    <tr role="row">
                        <td role="cell" class="excel-history-time"><time datetime="{{ $h->exported_at->toIso8601String() }}">{{ $h->exported_at->format('Y/m/d H:i') }}</time></td>
                        <td role="cell">{{ $h->target_year }}年</td>
                        <td role="cell">{{ ['summary' => 'まとめ', 'details' => '明細'][$h->mode] ?? $h->mode }}</td>
                        <td role="cell">{{ number_format($h->row_count) }}行</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @if ($history->hasPages())
        <nav class="excel-pagination" aria-label="出力履歴のページ">
            @if ($history->previousPageUrl()) <a class="button button-secondary" href="{{ $history->previousPageUrl() }}" rel="prev">新しい履歴</a> @endif
            <span>{{ $history->currentPage() }} / {{ $history->lastPage() }} ページ（全{{ $history->total() }}件）</span>
            @if ($history->nextPageUrl()) <a class="button button-secondary" href="{{ $history->nextPageUrl() }}" rel="next">古い履歴</a> @endif
        </nav>
    @endif
</section>
