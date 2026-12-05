{{-- 1〜12月のグラフ。CSS のバーと同じ内容の表を併記する。$summary --}}
@php($max = max($summary['chart_max']['eligible'], 1))
<section aria-labelledby="chart-heading">
    <h2 id="chart-heading">月別（1〜12月）</h2>
    <ol class="month-chart">
        @foreach ($summary['by_month'] as $m)
            <li class="month-chart__row">
                <span class="month-chart__label">{{ $m['month'] }}月</span>
                <span class="month-chart__bar month-chart__bar--eligible" style="width: {{ round($m['eligible'] / $max * 100, 1) }}%"></span>
                <span class="month-chart__bar month-chart__bar--net" aria-hidden="true" style="width: {{ round($m['net'] / $max * 100, 1) }}%">
                    @foreach ($m['family_net'] as $family)
                        @if ($family['net'] > 0)
                            <span style="flex: {{ $family['net'] }}; @if ($family['color']) --family-color: {{ $family['color'] }} @endif"></span>
                        @endif
                    @endforeach
                </span>
                <span class="month-chart__text">対象額 {{ number_format($m['eligible']) }}円 / 差引対象医療費 {{ number_format($m['net']) }}円</span>
                @if ($m['net'] > 0)
                    <ul class="month-chart__families" aria-label="{{ $m['month'] }}月の家族別差引額">
                        @foreach ($m['family_net'] as $family)
                            @if ($family['net'] > 0)
                                <li><x-family-label :name="$family['name']" :color="$family['color']" /> {{ number_format($family['net']) }}円</li>
                            @endif
                        @endforeach
                    </ul>
                @endif
            </li>
        @endforeach
    </ol>
    <table>
        <caption>月別の金額（グラフと同じ内容）</caption>
        <thead>
            <tr><th scope="col">月</th><th scope="col">件数</th><th scope="col">支払総額</th><th scope="col">対象額</th><th scope="col">適用補填</th><th scope="col">差引対象医療費</th></tr>
        </thead>
        <tbody>
            @foreach ($summary['by_month'] as $m)
                <tr>
                    <th scope="row">{{ $m['month'] }}月</th>
                    <td>{{ number_format($m['count']) }}</td>
                    <td>{{ number_format($m['paid']) }}円</td>
                    <td>{{ number_format($m['eligible']) }}円</td>
                    <td>{{ number_format($m['applied']) }}円</td>
                    <td>{{ number_format($m['net']) }}円</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</section>
