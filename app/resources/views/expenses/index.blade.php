{{-- 医療費・交通費の一覧。$search, $expenses, $totals, $members, $providers, $filedYears, $trashedCount --}}
<x-layout title="医療費・交通費の一覧">
    <h1>医療費・交通費の一覧</h1>

    <div class="button-row button-row-mobile-split">
        <a class="button button-add" href="{{ route('expenses.create') }}"><x-ui-icon name="plus" />医療費を追加</a>
        <a class="button button-add" href="{{ route('expenses.create', ['kind' => 'transit']) }}"><x-ui-icon name="plus" />交通費を追加</a>
        <a class="button button-secondary" href="{{ route('expenses.trash') }}"><x-ui-icon name="trash" />ゴミ箱（{{ $trashedCount }}件）</a>
    </div>

    @include('expenses._filter', ['search' => $search, 'action' => route('expenses.index'), 'members' => $members, 'providers' => $providers])

    <p>
        該当 {{ number_format($totals['count']) }}件 ／ 支払額合計 {{ number_format($totals['paid']) }}円 ／ 対象額合計 {{ number_format($totals['eligible']) }}円
    </p>

    @if ($expenses->isEmpty())
        <p>{{ count($search->activeFilters()) > 0 ? '該当する記録はありません。' : '記録はまだありません。' }}</p>
    @else
        <table class="mobile-record-table" data-fit-table role="table">
            <thead role="rowgroup">
                <tr role="row">
                    <th role="columnheader" scope="col">通院日</th>
                    <th role="columnheader" scope="col">種別</th>
                    <th role="columnheader" scope="col">家族</th>
                    <th role="columnheader" scope="col">医療機関・交通機関</th>
                    <th role="columnheader" scope="col">支払額</th>
                    <th role="columnheader" scope="col">対象額</th>
                    <th role="columnheader" scope="col">区分</th>
                    <th role="columnheader" scope="col">状態</th>
                    <th role="columnheader" scope="col">操作</th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                @foreach ($expenses as $expense)
                    @php($color = \App\Models\FamilyMember::displayColor($expense->familyMember?->color))
                    <tr role="row" @if ($color) class="family-colored-row" style="--family-color: {{ $color }}" @endif>
                        @include('expenses._summary', ['expense' => $expense])
                        <td role="cell" class="mobile-row-wide">@include('expenses._row-actions', ['expense' => $expense, 'filedYears' => $filedYears])</td>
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
