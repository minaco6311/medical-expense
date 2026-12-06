<details class="receipt-delete" @if ($errors->hasAny(['receipt_delete', 'receipt_uuid', 'confirm_image_delete'])) open @endif>
    <summary class="button receipt-delete-trigger"><x-ui-icon name="trash" />画像を削除</summary>
    <form method="POST" action="{{ route('expenses.receipt.destroy', $expense) }}">
        @csrf
        @method('DELETE')
        <input type="hidden" name="receipt_uuid" value="{{ $receipt->uuid }}">
        @if ($fromDraft ?? false)
            <input type="hidden" name="from_draft" value="1">
        @endif
        @if ($errors->hasAny(['receipt_delete', 'receipt_uuid', 'confirm_image_delete']) && ! ($fromDraft ?? false))
            <p role="alert">{{ $errors->first('receipt_delete') ?: $errors->first('receipt_uuid') ?: $errors->first('confirm_image_delete') }}</p>
        @endif
        <p>削除した画像は元に戻せません。保存済みの医療費の内容と読み取り済みの候補は残ります。</p>
        @if (($fromDraft ?? false) && $expense->isDraft())
            <p><small>入力中の内容がある場合は、先に下書きとして保存してください。</small></p>
        @endif
        <p><label><input type="checkbox" name="confirm_image_delete" value="1" required> この領収書画像を削除する</label></p>
        @if (($filed ?? false) || session('receipt_delete_filed_year'))
            <p><label><input type="checkbox" name="confirm[filed_year]" value="1" required> 申告済みの記録を変更することを確認しました</label></p>
        @endif
        <button type="submit" class="button-danger receipt-delete-submit"><x-ui-icon name="trash" />画像を削除する</button>
    </form>
</details>
