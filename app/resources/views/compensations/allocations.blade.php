{{-- 配賦入力。$compensation, $candidates(記録), $mine(記録ID=>この給付の配賦額), $others(記録ID=>他の給付の配賦合計), $stale, $filedYears --}}
@php
    $yen = fn (int $v): string => number_format($v).'円';
    $old = old('allocations');
@endphp
<x-layout title="配賦の入力">
    <h1>配賦の入力</h1>
    <p class="page-back"><a class="button button-back" href="{{ route('compensations.index', ['year' => $compensation->target_year]) }}"><x-ui-icon name="arrow-left" />補填の検討へ戻る</a></p>

    <dl>
        <dt>給付</dt><dd>#{{ $compensation->id }}（{{ $compensation->kind->label() }}）</dd>
        <dt>対象年</dt><dd>{{ $compensation->target_year }}年</dd>
        <dt>給付額</dt><dd>{{ $yen($compensation->amount) }}</dd>
        <dt>現在の配賦済み</dt><dd>{{ $yen((int) $mine->sum()) }}</dd>
        <dt>現在の未配賦</dt><dd>{{ $yen($compensation->amount - (int) $mine->sum()) }}</dd>
    </dl>
    <p>配賦は自動では行いません。配賦合計は給付額以下にしてください。配賦額が対象額より大きいと、適用額は対象額までで、超過は他の記録には回りません。</p>

    @if (in_array($compensation->target_year, $filedYears, true))
        <p role="note">申告済みの{{ $compensation->target_year }}年です。配賦を変更するときは確認が必要です。</p>
    @endif

    @if ($errors->any())
        <div role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
    @endif

    @if ($stale->isNotEmpty())
        <div role="alert">
            <p>下書き・ゴミ箱・年度違い・対象外などの記録への配賦が {{ $stale->count() }} 件（{{ $yen((int) $stale->sum()) }}）あります。この画面で保存すると解除されます。</p>
        </div>
    @endif

    <form method="POST" action="{{ route('compensations.allocations.update', $compensation) }}" data-allocations-form>
        @csrf
        @method('PUT')
        <table>
            <thead>
                <tr>
                    <th scope="col">支払日</th><th scope="col">家族</th><th scope="col">医療機関・交通機関</th>
                    <th scope="col">対象額</th><th scope="col">他の給付の配賦</th>
                    <th scope="col">この給付の配賦額（円）</th>
                    <th scope="col">適用額（保存前の値）</th><th scope="col">超過（保存前の値）</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($candidates as $expense)
                    @php
                        $eligible = $expense->excluded ? 0 : (int) ($expense->eligible_amount ?? 0);
                        $current = (int) ($mine[$expense->id] ?? 0);
                        $other = (int) ($others[$expense->id] ?? 0);
                        $total = $current + $other;
                        $applied = min($eligible, $total);
                        $prior = is_array($old) ? ($old[$expense->id] ?? 0) : $current;
                        $value = is_scalar($prior) ? $prior : $current;
                    @endphp
                    <tr>
                        <td>{{ $expense->paid_on?->format('Y-m-d') }}</td>
                        <td><x-family-label :name="$expense->familyMember?->name ?? '家族未設定'" :color="$expense->familyMember?->color" /></td>
                        <td>{{ $expense->medicalProvider?->name }}</td>
                        <td>{{ $yen($eligible) }}</td>
                        <td>{{ $yen($other) }}</td>
                        <td>
                            @if ($eligible > 0)
                                <label><span class="visually-hidden">記録 #{{ $expense->id }} の配賦額</span>
                                    <input type="number" name="allocations[{{ $expense->id }}]" data-expense-id="{{ $expense->id }}" min="0" step="1" value="{{ $value }}"></label>
                            @else
                                対象外または対象額0円のため配賦できません
                            @endif
                        </td>
                        <td>{{ $yen($applied) }}</td>
                        <td>{{ $yen($total - $applied) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8">{{ $compensation->target_year }}年の確定済みの記録がありません。</td></tr>
                @endforelse
            </tbody>
        </table>
        @include('expenses._confirmations', ['messages' => session('confirmations', [])])
        <input type="hidden" name="allocation_complete" value="1">
        <div class="button-row button-row-mobile-fill"><button type="submit"><x-ui-icon name="check" />配賦を保存</button></div>
    </form>
</x-layout>
