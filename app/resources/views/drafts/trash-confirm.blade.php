<x-layout title="下書きの一括移動">
    <h1>{{ $drafts->count() }}件の下書きをゴミ箱へ移す</h1>

    <section class="app-panel" aria-labelledby="trash-selection-heading">
        <h2 id="trash-selection-heading">対象の下書き</h2>
        @if ($error)
            <p role="alert">{{ $error }}</p>
        @endif
        <ul>
            @foreach ($drafts as $draft)
                <li>
                    下書き #{{ $draft->id }}
                    @if ($draft->medicalExpense->paid_on)
                        {{ $draft->medicalExpense->paid_on->format('Y/m/d') }}
                    @endif
                    {{ $draft->medicalExpense->receipt ? '画像あり' : '画像なし' }}
                </li>
            @endforeach
        </ul>
        <p>画像付きの下書きは画像も一緒に移動します。ゴミ箱から復元できます。</p>

        <form method="POST" action="{{ route('drafts.trash.destroy') }}">
            @csrf
            @method('DELETE')
            @foreach ($drafts as $draft)
                <input type="hidden" name="draft_ids[]" value="{{ $draft->id }}">
            @endforeach
            <p><label><input type="checkbox" name="confirm[trash_drafts]" value="1" required> 選んだ{{ $drafts->count() }}件をゴミ箱へ移すことを確認しました</label></p>
            @if ($filedYears)
                <p><label><input type="checkbox" name="confirm[filed_year]" value="1" required> 申告済みの{{ implode('年・', $filedYears) }}年の記録を変更することを確認しました</label></p>
            @endif
            <div class="button-row button-row-mobile-fill">
                <button type="submit" class="button-danger"><x-ui-icon name="trash" />{{ $drafts->count() }}件をゴミ箱へ移す</button>
                <a class="button button-secondary" href="{{ route('drafts.index') }}#pending-heading"><x-ui-icon name="x" />キャンセル</a>
            </div>
        </form>
    </section>
</x-layout>
