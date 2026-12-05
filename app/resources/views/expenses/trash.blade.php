{{-- ゴミ箱。$search, $expenses, $filedYears --}}
<x-layout title="ゴミ箱">
    <h1>ゴミ箱</h1>

    <p><a href="{{ route('expenses.index') }}">医療費・交通費の一覧へ戻る</a></p>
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
                    <th scope="col">削除日時</th>
                    <th scope="col">操作</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($expenses as $expense)
                    @php($filed = $expense->year() !== null && in_array($expense->year(), $filedYears, true))
                    @php($color = \App\Models\FamilyMember::displayColor($expense->familyMember?->color))
                    <tr @if ($color) class="family-colored-row" style="--family-color: {{ $color }}" @endif>
                        @include('expenses._summary', ['expense' => $expense])
                        <td>{{ $expense->deleted_at->format('Y-m-d H:i') }}</td>
                        <td>
                            <form method="POST" action="{{ route('expenses.restore', $expense) }}">
                                @csrf
                                @if ($filed)
                                    <label>
                                        <input type="checkbox" name="confirm[filed_year]" value="1" required>
                                        申告済みの{{ $expense->year() }}年の記録であることを確認しました
                                    </label>
                                @endif
                                <button type="submit">復元</button>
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
                                <button type="submit">完全に削除</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @include('expenses._pagination', ['expenses' => $expenses])
    @endif
</x-layout>
