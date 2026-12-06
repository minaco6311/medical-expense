<x-layout title="ホーム" :report-year="$year">
    <div class="home-page">
        <h1>ホーム</h1>
        <ul class="home-shortcuts" aria-label="すばやく記録する">
            <li><a class="button home-shortcut home-shortcut-primary" href="{{ route('drafts.index') }}"><x-ui-icon name="camera" />領収書撮影</a></li>
            <li><a class="button home-shortcut" href="{{ route('expenses.create') }}"><x-ui-icon name="pen" />手入力</a></li>
            <li><a class="button home-shortcut" href="{{ route('expenses.create', ['kind' => 'transit']) }}"><x-ui-icon name="train" />交通費</a></li>
        </ul>

        <form class="report-year" method="GET" action="{{ route('home') }}">
            <label>対象年
                <select name="year">
                    @foreach ($years as $y)
                        <option value="{{ $y }}" @selected($y === $year)>{{ $y }}年</option>
                    @endforeach
                </select>
            </label>
            <button type="submit">表示</button>
        </form>

        <section class="app-panel excel-entry home-tax" aria-labelledby="tax-preparation">
            <div>
                <h2 id="tax-preparation">確定申告の準備</h2>
                <p><small>国税庁の医療費集計フォームを作成</small></p>
            </div>
            <x-excel-link :year="$year">{{ $year }}年のExcel出力</x-excel-link>
        </section>

        <h2>{{ $year }}年の医療費</h2>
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
        <div class="home-section-header">
            <h2>家族別</h2>
            <a href="{{ route('summary.index', ['year' => $year]) }}">詳しい集計を見る <span aria-hidden="true">›</span></a>
        </div>

        <div class="home-family-detail">
            @include('summary._table', ['caption' => $year.'年の家族別', 'rows' => $summary['by_family'], 'columns' => ['家族' => 'name']])
        </div>
        <ul class="home-family-list" aria-label="家族別の差引対象医療費">
            @forelse ($summary['by_family'] as $family)
                <li><x-family-label :name="$family['name']" :color="$family['family_color']" /><strong>{{ number_format($family['net']) }}円</strong></li>
            @empty
                <li>該当する記録はありません。</li>
            @endforelse
        </ul>

        <h2>未確認の下書き</h2>
        <p>
            {{ $unconfirmed['total'] }}件
            @if ($unconfirmed['undated'] > 0)（うち通院日なし {{ $unconfirmed['undated'] }}件）@endif
        </p>
        @if ($unconfirmed['total'] > 0)
            <p><a class="button button-secondary" href="{{ route('expenses.index', ['status' => 'draft']) }}">下書きを確認する<x-ui-icon name="chevron-right" /></a></p>
        @endif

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
    </div>
</x-layout>
