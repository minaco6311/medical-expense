{{-- 主要金額。$t = totals --}}
<dl>
    <dt>記録数</dt><dd>{{ number_format($t['count']) }}件</dd>
    <dt>支払総額</dt><dd>{{ number_format($t['paid']) }}円</dd>
    <dt>対象額</dt><dd>{{ number_format($t['eligible']) }}円</dd>
    <dt>対象外額</dt><dd>{{ number_format($t['excluded']) }}円</dd>
    <dt>補填の実額（年の登録額）</dt><dd>{{ number_format($t['recorded_actual']) }}円</dd>
    <dt>補填の見込額（年の登録額）</dt><dd>{{ number_format($t['recorded_estimated']) }}円</dd>
    <dt>記録への配賦（表示中の範囲）</dt><dd>実額 {{ number_format($t['allocated_actual']) }}円 / 見込額 {{ number_format($t['allocated_estimated']) }}円</dd>
    <dt>適用補填（記録ごとに対象額を上限）</dt><dd>{{ number_format($t['applied']) }}円（実額 {{ number_format($t['applied_actual']) }}円 / 見込額 {{ number_format($t['applied_estimated']) }}円）</dd>
    <dt>差引対象医療費</dt><dd><strong>{{ number_format($t['net']) }}円</strong></dd>
</dl>
<p>差引対象医療費は、このアプリでの集計値です。税務上の控除額・還付額ではありません。申告時に確認してください。</p>
