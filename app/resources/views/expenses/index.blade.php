{{-- 医療費・交通費の一覧。$search, $expenses, $totals, $members, $providers, $filedYears, $trashedCount --}}
<x-layout title="医療費・交通費の一覧">
    <h1>医療費・交通費の一覧</h1>

    <p>
        <a href="{{ route('expenses.create') }}">医療費を追加</a>
        ／ <a href="{{ route('expenses.create', ['kind' => 'transit']) }}">交通費を追加</a>
        ／ <a href="{{ route('expenses.trash') }}">ゴミ箱（{{ $trashedCount }}件）</a>
    </p>

    @include('expenses._filter', ['search' => $search, 'action' => route('expenses.index'), 'members' => $members, 'providers' => $providers])

    <p>
        該当 {{ number_format($totals['count']) }}件 ／ 支払額合計 {{ number_format($totals['paid']) }}円 ／ 対象額合計 {{ number_format($totals['eligible']) }}円
    </p>

    @if ($expenses->isEmpty())
        <p>{{ count($search->activeFilters()) > 0 ? '該当する記録はありません。' : '記録はまだありません。' }}</p>
    @else
        <table>
            <thead>
                <tr>
                    <th scope="col">通院日</th>
                    <th scope="col">種別</th>
                    <th scope="col">家族</th>
                    <th scope="col">医療機関・交通機関</th>
                    <th scope="col">支払額</th>
                    <th scope="col">対象額</th>
                    <th scope="col">区分</th>
                    <th scope="col">状態</th>
                    <th scope="col">操作</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($expenses as $expense)
                    @php($color = \App\Models\FamilyMember::displayColor($expense->familyMember?->color))
                    <tr @if ($color) class="family-colored-row" style="--family-color: {{ $color }}" @endif>
                        @include('expenses._summary', ['expense' => $expense])
                        <td>@include('expenses._row-actions', ['expense' => $expense, 'filedYears' => $filedYears])</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @include('expenses._pagination', ['expenses' => $expenses])
    @endif

    @if (session('confirmations'))
        <div role="alert">
            <p>確認が必要な操作です。対象の行の確認欄にチェックしてからもう一度操作してください。</p>
            <ul>
                @foreach (session('confirmations') as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</x-layout>
