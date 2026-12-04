{{-- 確認が必要な操作の説明とチェック欄。$messages: 確認キー => 説明（サーバーが ConfirmationRequired で返したもの） --}}
@if (! empty($messages))
    <section role="alert" aria-labelledby="confirm-heading">
        <h2 id="confirm-heading">確認が必要です</h2>
        @foreach ($messages as $key => $message)
            <p>
                <label>
                    <input type="checkbox" name="confirm[{{ $key }}]" value="1">
                    {{ $message }} 内容を確認しました。
                </label>
            </p>
        @endforeach
        <p><small>チェックしてもう一度送信してください。</small></p>
    </section>
@endif
