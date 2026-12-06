{{-- 一覧の操作列。$expense, $filedYears --}}
@php($filed = $expense->year() !== null && in_array($expense->year(), $filedYears, true))
<div class="inline-actions button-row">
    <a class="button button-secondary" href="{{ route('expenses.show', $expense) }}">詳細</a>
    <a class="button button-secondary" href="{{ route('expenses.edit', $expense) }}"><x-ui-icon name="pen" />編集</a>
    <form method="POST" action="{{ route('expenses.destroy', $expense) }}">
        @csrf
        @method('DELETE')
        @if ($filed)
            <label>
                <input type="checkbox" name="confirm[filed_year]" value="1" required>
                申告済みの{{ $expense->year() }}年の記録であることを確認しました
            </label>
        @endif
        <button type="submit" class="button-danger-outline"><x-ui-icon name="trash" />ゴミ箱へ</button>
    </form>

</div>
