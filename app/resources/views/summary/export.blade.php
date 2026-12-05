<x-layout title="Excel出力の確認">
    @php($f = $plan['figures'])
    <h1>{{ $plan['year'] }}年 Excel出力の確認</h1>

    @if ($errors->has('export'))
        <div role="alert"><p>{{ $errors->first('export') }}</p></div>
    @endif

    <form method="GET" action="{{ route('summary.export') }}">
        <input type="hidden" name="year" value="{{ $plan['year'] }}">
        <label for="export-mode">出力方式</label>
        <select id="export-mode" name="mode">
            @foreach ($modes as $value => $label)
                <option value="{{ $value }}" @selected($plan['mode'] === $value)>{{ $label }}</option>
            @endforeach
        </select>
        <button type="submit">方式を変えて確認する</button>
    </form>

    <table>
        <caption>出力前の確認</caption>
        <tbody>
            <tr><th scope="row">年度</th><td>{{ $plan['year'] }}年</td></tr>
            <tr><th scope="row">方式</th><td>{{ $modes[$plan['mode']] }}</td></tr>
            <tr><th scope="row">出力件数</th><td>{{ number_format($f['rows']) }}行（上限 {{ number_format(\App\Services\Exports\MedicalTaxExportPlanner::MAX_ROWS) }}行）</td></tr>
            <tr><th scope="row">対象額</th><td>{{ number_format($f['eligible']) }}円</td></tr>
            <tr><th scope="row">補填適用</th><td>{{ number_format($f['applied']) }}円</td></tr>
            <tr><th scope="row">差引</th><td>{{ number_format($f['net']) }}円</td></tr>
            <tr><th scope="row">未確認（下書き）</th><td>{{ number_format($f['unconfirmed']) }}件（出力しません）</td></tr>
            <tr><th scope="row">対象外</th><td>{{ number_format($f['excluded_count']) }}件（出力しません）／対象外額 {{ number_format($f['excluded_amount']) }}円</td></tr>
            <tr><th scope="row">重複候補</th><td>項目の一致 {{ number_format($f['duplicates']) }}組、画像の一致 {{ number_format($f['duplicate_images']) }}組</td></tr>
            <tr><th scope="row">未配賦の補填</th><td>{{ number_format($f['unallocated']) }}円</td></tr>
            <tr><th scope="row">補填の超過（対象額を超えた配賦）</th><td>{{ number_format($f['excess']) }}円（他の記録へ流用しません）</td></tr>
        </tbody>
    </table>

    @if ($plan['includes_estimated'])
        <p role="note">適用補填に見込額が含まれています。</p>
    @endif

    @php($stops = $plan['stops'])
    @if ($templateError)
        @php($stops[] = $templateError)
    @endif

    @if ($stops !== [])
        <div role="alert">
            <p>次の項目があるため出力できません。</p>
            <ul>@foreach ($stops as $stop)<li>{{ $stop }}</li>@endforeach</ul>
            <p><a href="{{ route('summary.index', ['year' => $plan['year']]) }}">集計に戻る</a></p>
        </div>
    @else
        <form method="POST" data-download action="{{ route('summary.export.download') }}">
            @csrf
            <input type="hidden" name="year" value="{{ $plan['year'] }}">
            <input type="hidden" name="mode" value="{{ $plan['mode'] }}">
            <input type="hidden" name="fingerprint" value="{{ $plan['fingerprint'] }}">
            <p>
                <label>
                    <input type="checkbox" name="confirm" value="1" required>
                    確定済みの記録だけを出力することを確認しました（下書き・対象外・ゴミ箱は含まれません）
                </label>
            </p>
            <button type="submit">Excelをダウンロードする</button>
        </form>
    @endif

    <h2>出力履歴</h2>
    @if ($history->isEmpty())
        <p>まだ出力していません。</p>
    @else
        <ul>
            @foreach ($history as $h)
                <li>{{ $h->target_year }}年／{{ $modes[$h->mode] ?? $h->mode }}／{{ number_format($h->row_count) }}行／{{ $h->exported_at->format('Y-m-d H:i') }}</li>
            @endforeach
        </ul>
    @endif
</x-layout>
