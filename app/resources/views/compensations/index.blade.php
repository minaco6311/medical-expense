{{-- 補填の検討。$report(CompensationReport::forYear), $years, $year, $filedYears --}}
@php
    $t = $report['totals'];
    $yen = fn (int $v): string => number_format($v).'円';
    $states = ['unallocated' => '未配賦', 'partial' => '一部のみ配賦', 'full' => '配賦済み'];
@endphp
<x-layout title="補填の検討">
    <h1>補填の検討（{{ $year }}年）</h1>

    <form class="inline-actions" method="GET" action="{{ route('compensations.index') }}">
        <label>年度
            <select name="year">
                @foreach (collect($years)->push($year)->unique()->sortDesc() as $y)
                    <option value="{{ $y }}" @selected($y === $year)>{{ $y }}年</option>
                @endforeach
            </select>
        </label>
        <button type="submit">表示</button>
        <a class="button button-add" href="{{ route('compensations.create', ['year' => $year]) }}"><x-ui-icon name="plus" />給付を登録</a>
    </form>

    @if (in_array($year, $filedYears, true))
        <p role="note">{{ $year }}年は申告済みです。給付や配賦を変更するときは確認が必要です。</p>
    @endif

    @if ($errors->any())
        <div role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
    @endif
    @if (session('confirmations'))
        <div role="alert">
            <p>確認が必要な操作です。対象の給付の確認欄にチェックしてからもう一度操作してください。</p>
            <ul>@foreach (session('confirmations') as $message)<li>{{ $message }}</li>@endforeach</ul>
        </div>
    @endif

    <section aria-labelledby="export-heading">
        <h2 id="export-heading">集計・Excel 出力の可否</h2>
        @if ($report['can_export'])
            <p role="status">出力できます。@if ($report['includes_estimated']) ただし見込額を {{ $yen($t['applied_estimated']) }} 含んでいます。@endif</p>
        @else
            <div role="alert">
                <p>次の理由で出力をブロックしています。</p>
                <ul>@foreach ($report['blockers'] as $reason)<li>{{ $reason }}</li>@endforeach</ul>
            </div>
        @endif
    </section>

    <section aria-labelledby="totals-heading">
        <h2 id="totals-heading">合計</h2>
        <dl>
            <dt>控除対象額の合計</dt><dd>{{ $yen($t['eligible_total']) }}</dd>
            <dt>差引（対象額 − 適用額）</dt><dd>{{ $yen($t['net_total']) }}</dd>
            <dt>Excel 用補填（適用額の合計）</dt><dd>{{ $yen($t['excel_amount']) }}（実額分 {{ $yen($t['applied_actual']) }}／見込額分 {{ $yen($t['applied_estimated']) }}）</dd>
            <dt>実補填（実額の配賦合計）</dt><dd>{{ $yen($t['actual_compensation']) }}</dd>
            <dt>見込額の配賦合計</dt><dd>{{ $yen($t['estimated_compensation']) }}</dd>
            <dt>登録された給付</dt><dd>実額 {{ $yen($t['recorded_actual']) }}／見込額 {{ $yen($t['recorded_estimated']) }}</dd>
            <dt>超過（配賦額 − 適用額）</dt><dd>{{ $yen($t['excess_total']) }}</dd>
            <dt>未配賦</dt><dd>{{ $yen($t['unallocated_total']) }}</dd>
        </dl>
        <p><small>適用額は記録ごとに「対象額と配賦額の小さい方」です。超過分は他の記録には回りません。</small></p>
    </section>

    <section aria-labelledby="comp-heading">
        <h2 id="comp-heading">給付</h2>
        @if ($report['compensations'] === [])
            <p>この年の給付はありません。</p>
        @else
            <table class="mobile-record-table" data-fit-table role="table">
                <thead role="rowgroup">
                    <tr role="row">
                        <th role="columnheader" scope="col">給付</th><th role="columnheader" scope="col">種別</th><th role="columnheader" scope="col">金額</th>
                        <th role="columnheader" scope="col">配賦済み</th><th role="columnheader" scope="col">未配賦</th><th role="columnheader" scope="col">状態</th><th role="columnheader" scope="col">備考</th><th role="columnheader" scope="col">操作</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @foreach ($report['compensations'] as $line)
                        @php $c = $line['compensation']; @endphp
                        <tr role="row">
                            <td role="cell">#{{ $c->id }}</td>
                            <td role="cell">{{ $c->kind->label() }}</td>
                            <td role="cell" data-label="金額">{{ $yen($c->amount) }}</td>
                            <td role="cell" data-label="配賦済み">{{ $yen($line['allocated']) }}</td>
                            <td role="cell" data-label="未配賦">{{ $yen($line['unallocated']) }}</td>
                            <td role="cell">{{ $states[$line['state']] }}</td>
                            <td role="cell" class="preserve-lines mobile-row-wide">{{ $c->notes }}</td>
                            <td role="cell" class="mobile-row-wide">
                                <div class="inline-actions button-row">
                                    <a class="button button-secondary" href="{{ route('compensations.allocations.edit', $c) }}">配賦を入力</a>
                                    <a class="button button-secondary" href="{{ route('compensations.edit', $c) }}"><x-ui-icon name="pen" />修正</a>
                                    <form method="POST" action="{{ route('compensations.destroy', $c) }}">
                                        @csrf @method('DELETE')
                                        @if (in_array($c->target_year, $filedYears, true))
                                            <label><input type="checkbox" name="confirm[filed_year]" value="1"> 申告済み年度の削除を確認しました</label>
                                        @endif
                                        <button type="submit" class="button-danger-outline"><x-ui-icon name="trash" />削除</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>

    <section aria-labelledby="rec-heading">
        <h2 id="rec-heading">記録ごとの配賦と適用額</h2>
        @if ($report['records'] === [])
            <p>この年の確定済みの記録はありません。</p>
        @else
            <table>
                <thead>
                    <tr>
                        <th scope="col">支払日</th><th scope="col">記録</th><th scope="col">対象額</th>
                        <th scope="col">実額の配賦</th><th scope="col">見込額の配賦</th><th scope="col">配賦合計</th>
                        <th scope="col">適用額</th><th scope="col">超過</th><th scope="col">差引</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['records'] as $r)
                        <tr>
                            <td>{{ $r['expense']->paid_on?->format('Y-m-d') }}</td>
                            <td><a href="{{ route('expenses.show', $r['expense']) }}">#{{ $r['expense']->id }}</a></td>
                            <td>{{ $yen($r['eligible']) }}</td>
                            <td>{{ $yen($r['allocated_actual']) }}</td>
                            <td>{{ $yen($r['allocated_estimated']) }}</td>
                            <td>{{ $yen($r['allocated']) }}</td>
                            <td>{{ $yen($r['applied']) }}</td>
                            <td>{{ $yen($r['excess']) }}</td>
                            <td>{{ $yen($r['net']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>
</x-layout>
