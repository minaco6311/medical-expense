<x-layout title="ホーム">
    <h1>ホーム</h1>
    <p>{{ auth()->user()->name }} さん、ようこそ。</p>

    <p>
        <a href="{{ route('drafts.index') }}">領収書を撮影・取り込む</a>
        <a href="{{ route('expenses.create') }}">手入力で記録する</a>
    </p>

    <form method="GET" action="{{ route('home') }}">
        <label>年
            <select name="year">
                @foreach ($years as $y)
                    <option value="{{ $y }}" @selected($y === $year)>{{ $y }}年</option>
                @endforeach
            </select>
        </label>
        <button type="submit">表示</button>
    </form>

    <h2>{{ $year }}年の差引対象医療費</h2>
    @include('summary._warnings')
    @include('summary._money', ['t' => $summary['totals']])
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
                        {{ $expense->familyMember?->name ?? '家族未設定' }}
                        {{ $expense->medicalProvider?->name ?? '機関未設定' }}
                        {{ $expense->paid_amount !== null ? number_format($expense->paid_amount).'円' : '金額なし' }}
                        （{{ $expense->status->label() }}）
                    </a>
                </li>
            @endforeach
        </ul>
    @endif
</x-layout>
