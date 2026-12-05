<x-layout title="ホーム" :report-year="$year">
    <h1>ホーム</h1>
    <ul class="card-grid" aria-label="すばやく記録する">
        <li><a class="action-card" href="{{ route('drafts.index') }}"><strong>領収書を撮影・取り込む</strong></a></li>
        <li><a class="action-card" href="{{ route('expenses.create') }}"><strong>手入力で記録する</strong></a></li>
        <li><a class="action-card" href="{{ route('expenses.create', ['kind' => 'transit']) }}"><strong>交通費を記録する</strong></a></li>
    </ul>

    <form class="report-year" method="GET" action="{{ route('home') }}">
        <label>年
            <select name="year">
                @foreach ($years as $y)
                    <option value="{{ $y }}" @selected($y === $year)>{{ $y }}年</option>
                @endforeach
            </select>
        </label>
        <button type="submit">表示</button>
    </form>

    <section class="app-panel excel-entry" aria-labelledby="tax-preparation">
        <div>
            <h2 id="tax-preparation">確定申告の準備</h2>
            <p>登録した医療費を国税庁指定のExcel形式にまとめます。</p>
        </div>
        <x-excel-link :year="$year">{{ $year }}年の医療費をExcelに出力する</x-excel-link>
    </section>

    <h2>{{ $year }}年の差引対象医療費</h2>
    @include('summary._warnings')
    @php($totals = $summary['totals'])
    <dl class="metric-cards">
        <div class="metric-card">
            <dt>支払総額</dt><dd><strong>{{ number_format($totals['paid']) }}円</strong></dd>
        </div>
        <div class="metric-card">
            <dt>適用補填額</dt><dd><strong>{{ number_format($totals['applied']) }}円</strong></dd>
        </div>
        <div class="metric-card metric-card-emphasis">
            <dt>差引対象医療費</dt><dd><strong>{{ number_format($totals['net']) }}円</strong></dd>
        </div>
    </dl>
    <p><small>税務上の控除額・還付額は申告時に確認してください。</small></p>
    <p><a href="{{ route('summary.index', ['year' => $year]) }}">詳しい集計を見る</a></p>

    <h2>家族別</h2>
    @include('summary._table', ['caption' => $year.'年の家族別', 'rows' => $summary['by_family'], 'columns' => ['家族' => 'name']])

    <h2>未確認の下書き</h2>
    <p>
        {{ $unconfirmed['total'] }}件
        @if ($unconfirmed['undated'] > 0)（うち通院日なし {{ $unconfirmed['undated'] }}件）@endif
        <a href="{{ route('expenses.index', ['status' => 'draft']) }}">確認する</a>
    </p>

    <h2>最近の記録</h2>
    @if ($recent->isEmpty())
        <p>記録はまだありません。</p>
    @else
        <ul>
            @foreach ($recent as $expense)
                <li>
                    <a href="{{ route('expenses.show', $expense) }}">
                        {{ $expense->paid_on?->format('Y-m-d') ?? '通院日なし' }}
                        <x-family-label :name="$expense->familyMember?->name ?? '家族未設定'" :color="$expense->familyMember?->color" />
                        {{ $expense->medicalProvider?->name ?? '機関未設定' }}
                        {{ $expense->paid_amount !== null ? number_format($expense->paid_amount).'円' : '金額なし' }}
                        （{{ $expense->status->label() }}）
                    </a>
                </li>
            @endforeach
        </ul>
    @endif
</x-layout>
