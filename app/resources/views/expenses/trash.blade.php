{{-- ゴミ箱。$search, $expenses, $filedYears --}}
<x-layout title="ゴミ箱">
    <h1>ゴミ箱</h1>

    <p class="page-back"><a class="button button-back" href="{{ route('expenses.index') }}"><x-ui-icon name="arrow-left" />医療費・交通費の一覧へ戻る</a></p>
    <p>ゴミ箱の記録は集計や一覧に含まれません。復元するか、完全に削除できます（完全な削除は元に戻せません）。</p>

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

    @if ($search->hasErrors())
        <div role="alert">
            <ul>
                @foreach ($search->errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($expenses->isEmpty())
        <p>ゴミ箱は空です。</p>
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
                    <th role="columnheader" scope="col">削除日時</th>
                    <th role="columnheader" scope="col">操作</th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                @foreach ($expenses as $expense)
                    @php($filed = $expense->year() !== null && in_array($expense->year(), $filedYears, true))
                    @php($color = \App\Models\FamilyMember::displayColor($expense->familyMember?->color))
                    <tr role="row" @if ($color) class="family-colored-row" style="--family-color: {{ $color }}" @endif>
                        @include('expenses._summary', ['expense' => $expense])
                        <td role="cell" class="mobile-row-wide" data-label="削除日時">{{ $expense->deleted_at->format('Y-m-d H:i') }}</td>
                        <td role="cell" class="mobile-row-wide">
                            <div class="inline-actions">
                                <form method="POST" action="{{ route('expenses.restore', $expense) }}">
                                    @csrf
                                    @if ($filed)
                                        <label>
                                            <input type="checkbox" name="confirm[filed_year]" value="1" required>
                                            申告済みの{{ $expense->year() }}年の記録であることを確認しました
                                        </label>
                                    @endif
                                    <button type="submit" class="button-secondary"><x-ui-icon name="undo" />復元</button>
                                </form>

                                <form method="POST" action="{{ route('expenses.force-destroy', $expense) }}">
                                    @csrf
                                    @method('DELETE')
                                    <label>
                                        <input type="checkbox" name="confirm[force_delete]" value="1" required>
                                        完全に削除することを確認しました（元に戻せません）
                                    </label>
                                    @if ($filed)
                                        <label>
                                            <input type="checkbox" name="confirm[filed_year]" value="1" required>
                                            申告済みの{{ $expense->year() }}年の記録であることを確認しました
                                        </label>
                                    @endif
                                    <button type="submit" class="button-danger"><x-ui-icon name="trash" />完全に削除</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @include('expenses._pagination', ['expenses' => $expenses])
    @endif
</x-layout>
