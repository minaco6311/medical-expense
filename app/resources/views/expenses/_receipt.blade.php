{{-- 領収書画像の表示とアップロード・差替え。$expense（receipt を eager load 済み）, $filedYears --}}
@php
    $receipt = $expense->receipt;
    $filed = $expense->year() !== null && in_array($expense->year(), $filedYears, true);
@endphp
<section aria-labelledby="receipt-heading">
    <h2 id="receipt-heading">領収書の画像</h2>

    @if ($errors->has('receipt'))
        <div role="alert"><p>{{ $errors->first('receipt') }}</p></div>
    @endif

    @if ($receipt)
        <p>
            <a href="{{ route('expenses.receipt.show', $expense) }}" target="_blank" rel="noopener noreferrer">
                <img src="{{ route('expenses.receipt.preview', $expense) }}"
                     alt="領収書の画像（クリックで原寸表示）" style="max-width: 100%; height: auto;">
            </a>
        </p>
        <p><a href="{{ route('expenses.receipt.show', $expense) }}" target="_blank" rel="noopener noreferrer">原寸で開く</a>
            （{{ $receipt->width }}×{{ $receipt->height }}ピクセル、{{ number_format($receipt->size / 1024) }} KiB）</p>
        @include('expenses._receipt-delete')
    @else
        <p>領収書の画像はまだ登録されていません。</p>
    @endif

    <form method="POST" action="{{ route('expenses.receipt.store', $expense) }}" enctype="multipart/form-data">
        @csrf
        <div>
            <label for="receipt">{{ $receipt ? '画像を差し替える' : '画像をアップロードする' }}</label>
            <input id="receipt" name="receipt" type="file" accept="image/jpeg,image/png,image/webp" required>
            <p><small>JPEG・PNG・WebP（{{ app(\App\Services\Receipts\ReceiptImageProcessor::class)->maxBytesLabel() }}まで）。HEIC/HEIF は JPEG または PNG に変換してください。位置情報などの撮影情報は保存時に取り除かれます。</small></p>
        </div>
        @if ($filed)
            <label>
                <input type="checkbox" name="confirm[filed_year]" value="1" required>
                申告済みの{{ $expense->year() }}年の記録であることを確認しました
            </label>
        @endif
        <button type="submit"><x-ui-icon name="refresh" />{{ $receipt ? '差し替える' : 'アップロードする' }}</button>
    </form>
</section>
