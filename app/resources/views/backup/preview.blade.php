{{-- 復元プレビュー。$plan, $labels, $token, $expiresAt --}}
<x-layout title="復元の確認">
    <h1>復元の確認</h1>

    <p>バックアップの検証に成功しました（暗号化・改ざん・作成したアカウントを確認済み）。まだ何も復元していません。</p>
    <p>この確認は {{ \Illuminate\Support\Carbon::createFromTimestamp($expiresAt)->format('H:i') }} まで有効です。</p>

    <table class="mobile-record-table" data-fit-table role="table">
        <caption>復元される内容</caption>
        <thead role="rowgroup">
            <tr role="row">
                <th role="columnheader" scope="col">種類</th>
                <th role="columnheader" scope="col">追加される</th>
                <th role="columnheader" scope="col">既に同じ内容がある（そのまま）</th>
                <th role="columnheader" scope="col">競合</th>
            </tr>
        </thead>
        <tbody role="rowgroup">
            @foreach ($labels as $section => $label)
                <tr role="row">
                    <th scope="row" role="rowheader" class="mobile-row-wide">{{ $label }}</th>
                    <td role="cell" data-label="追加">{{ $plan['counts'][$section]['new'] }}件</td>
                    <td role="cell" data-label="一致">{{ $plan['counts'][$section]['same'] }}件</td>
                    <td role="cell" data-label="競合">{{ $plan['counts'][$section]['conflict'] }}件</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($plan['trashed'] > 0)
        <p>追加される記録のうち {{ $plan['trashed'] }} 件はゴミ箱の状態で復元されます。</p>
    @endif

    @if ($plan['conflict_total'] > 0)
        <div role="alert">
            <p>既存のデータと内容が異なる項目が {{ $plan['conflict_total'] }} 件あります。競合があるうちは復元できません（既存データは上書きしません）。</p>
            <ul>
                @foreach ($plan['conflicts'] as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
            @if ($plan['conflict_total'] > count($plan['conflicts']))
                <p>ほか {{ $plan['conflict_total'] - count($plan['conflicts']) }} 件</p>
            @endif
        </div>
        <form method="POST" action="{{ route('backup.cancel') }}">
            @csrf
            <button type="submit" class="button-secondary"><x-ui-icon name="x" />取りやめる</button>
        </form>
    @else
        <form method="POST" action="{{ route('backup.restore') }}" autocomplete="off">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">

            @if ($plan['filed_years'] !== [])
                <div role="alert">
                    <p>申告済みの年度（{{ implode('年・', $plan['filed_years']) }}年）に、記録または補填が追加されます。</p>
                    <label><input type="checkbox" name="confirm_filed" value="1"> 申告内容に影響しないか確認しました</label>
                </div>
            @endif

            <p><label>パスワード（もう一度入力） <input type="password" name="backup_password" required maxlength="200" autocomplete="off"></label></p>
            <p><label><input type="checkbox" name="confirm" value="1" required> 上の内容を確認しました。既存のデータは変更されず、不足分だけが追加されることを理解しています。</label></p>
            <button type="submit"><x-ui-icon name="check" />この内容で復元する</button>
        </form>
        <form method="POST" action="{{ route('backup.cancel') }}">
            @csrf
            <button type="submit" class="button-secondary"><x-ui-icon name="x" />取りやめる</button>
        </form>
    @endif
</x-layout>
