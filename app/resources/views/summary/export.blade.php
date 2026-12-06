<x-layout title="Excel出力" :report-year="$plan['year']">
    @php
        $f = $plan['figures'];
        $stops = $templateError ? [...$plan['stops'], $templateError] : $plan['stops'];
        $limit = number_format(\App\Services\Exports\MedicalTaxExportPlanner::MAX_ROWS);
    @endphp

    <h1>Excel出力</h1>
    <p>国税庁の医療費集計フォームを作成します。</p>
    <p>対象年の確定済みで控除対象の記録全体を出力します。</p>

    @if ($errors->has('export'))
        <p role="alert">{{ $errors->first('export') }}</p>
    @endif

    <form method="GET" action="{{ route('summary.export') }}" class="excel-steps" data-excel-options>
        <section class="app-panel excel-step" aria-labelledby="excel-year-heading">
            <h2 id="excel-year-heading"><span class="excel-step-number">STEP 1</span> 対象年を選択</h2>
            <label for="excel-year">対象年</label>
            <select name="year" id="excel-year">
                @foreach ($years as $year)
                    <option value="{{ $year }}" @selected($plan['year'] === $year)>{{ $year }}年</option>
                @endforeach
            </select>
        </section>

        <section class="app-panel excel-step" aria-labelledby="excel-mode-heading">
            <h2 id="excel-mode-heading"><span class="excel-step-number">STEP 2</span> 出力方式を選択</h2>
            <fieldset class="excel-choices" aria-labelledby="excel-mode-heading">
                <label class="excel-choice">
                    <input type="radio" name="mode" value="summary" @checked($plan['mode'] === 'summary')
                           aria-labelledby="excel-mode-summary" aria-describedby="excel-summary-description">
                    <span class="excel-choice-body">
                        <strong id="excel-mode-summary">まとめて出力する</strong>
                        <small class="excel-choice-note">確定申告向け・おすすめ</small>
                        <span id="excel-summary-description">同じ家族・同じ医療機関などの医療費をまとめて出力します。</span>
                        <small>表示例（サンプル）　本人が同じ歯科を3回利用</small>
                        <span class="excel-sample">
                            <span><b>家族</b><b>医療機関</b><b>金額</b></span>
                            <span><span><x-family-label name="本人" color="#FF72C6" /></span><span>歯科</span><span>9,000円</span></span>
                        </span>
                        <strong>3件を1行にまとめて出力</strong>
                    </span>
                </label>
                <label class="excel-choice">
                    <input type="radio" name="mode" value="details" @checked($plan['mode'] === 'details')
                           aria-labelledby="excel-mode-details" aria-describedby="excel-details-description">
                    <span class="excel-choice-body">
                        <strong id="excel-mode-details">明細で出力する</strong>
                        <span id="excel-details-description">登録した医療費を1件ずつ出力します。</span>
                        <small>表示例（サンプル）　本人が同じ歯科を3回利用</small>
                        <span class="excel-sample">
                            <span><b>家族</b><b>医療機関</b><b>金額</b></span>
                            @foreach ([2500, 3000, 3500] as $example)
                                <span><span><x-family-label name="本人" color="#FF72C6" /></span><span>歯科</span><span>{{ number_format($example) }}円</span></span>
                            @endforeach
                        </span>
                        <strong>3件を3行で出力</strong>
                    </span>
                </label>
            </fieldset>
            <button type="submit" class="button-secondary" data-excel-update>出力内容を更新する</button>
        </section>
    </form>

    <section class="app-panel excel-step" id="excel-preview" aria-labelledby="excel-preview-heading">
        <h2 id="excel-preview-heading"><span class="excel-step-number">STEP 3</span> 出力内容を確認</h2>
        @if ($stops !== [])
            <div class="excel-warning" role="alert">
                <strong>出力できない項目を確認してください。</strong>
                <ul>@foreach ($stops as $stop)<li>{{ $stop }}</li>@endforeach</ul>
            </div>
        @endif

        <dl class="excel-metrics">
            <div><dt>対象年</dt><dd>{{ $plan['year'] }}年</dd></div>
            <div><dt>出力方式</dt><dd>{{ $modes[$plan['mode']] }}</dd></div>
            <div class="excel-metric-major">
                <dt>出力件数</dt><dd><strong>{{ number_format($f['rows']) }}行</strong><small>元の記録 {{ number_format($f['records']) }}件</small></dd>
            </div>
            <div><dt>対象医療費</dt><dd>{{ number_format($f['eligible']) }}円</dd></div>
            <div><dt>補填金額（適用額）</dt><dd>{{ number_format($f['applied']) }}円</dd></div>
            <div class="excel-metric-major"><dt>差引対象医療費</dt><dd><strong>{{ number_format($f['net']) }}円</strong></dd></div>
        </dl>

        <h3>出力前のチェック</h3>
        <dl class="excel-checks">
            <div><dt>未確認の下書き</dt><dd>{{ number_format($f['unconfirmed']) }}件（出力対象外）</dd></div>
            <div><dt>対象外の記録・金額</dt><dd>{{ number_format($f['excluded_count']) }}件 ／ {{ number_format($f['excluded_amount']) }}円</dd></div>
            <div><dt>重複候補</dt><dd>項目 {{ number_format($f['duplicates']) }}組 ／ 画像 {{ number_format($f['duplicate_images']) }}組</dd></div>
            <div><dt>未配賦の補填</dt><dd>{{ number_format($f['unallocated']) }}円</dd></div>
            <div><dt>補填の超過</dt><dd>{{ number_format($f['excess']) }}円</dd></div>
            <div><dt>Excelの最大出力行数</dt><dd>{{ $limit }}行。超える場合は、まとめ方式または対象記録をご確認ください。</dd></div>
        </dl>

        @if ($plan['includes_estimated'])
            <p role="note">適用補填に見込額が含まれています。</p>
        @endif

        @if ($stops === [])
            <form method="POST" class="excel-download" data-download data-excel-download action="{{ route('summary.export.download') }}">
                @csrf
                <input type="hidden" name="year" value="{{ $plan['year'] }}">
                <input type="hidden" name="mode" value="{{ $plan['mode'] }}">
                <input type="hidden" name="fingerprint" value="{{ $plan['fingerprint'] }}">
                <label>
                    <input type="checkbox" name="confirm" value="1" required autocomplete="off">
                    表示内容と、確定済みの記録だけを出力することを確認しました。
                </label>
                <button type="submit" class="excel-button"><x-excel-icon /> <span>Excelをダウンロードする</span></button>
                <p data-excel-download-status role="status" hidden></p>
                <p data-excel-download-error role="alert" hidden></p>
            </form>
        @endif
    </section>

    @include('summary._export-history')

    <nav class="excel-return" aria-label="戻る">
        <a class="button button-back" href="{{ route('home', ['year' => $plan['year']]) }}"><x-ui-icon name="arrow-left" />ホームに戻る</a>
        <a class="button button-back" href="{{ route('summary.index', ['year' => $plan['year']]) }}"><x-ui-icon name="arrow-left" />集計に戻る</a>
    </nav>
</x-layout>
