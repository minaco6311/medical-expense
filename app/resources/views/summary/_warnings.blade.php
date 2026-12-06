{{-- 補填の警告。集計は常に表示し、Excel 出力にも引き継ぐ。$summary --}}
@php($c = $summary['compensation'])
@if ($c['blockers'] !== [])
    <div role="alert">
        <p>補填に未解決の項目があります。集計は表示しますが、Excel 出力の前に確認してください。</p>
        <ul>
            @foreach ($c['blockers'] as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
        <p><a class="button button-secondary" href="{{ route('compensations.index') }}">補填を確認する<x-ui-icon name="chevron-right" /></a></p>
    </div>
@endif
@if ($c['includes_estimated'])
    <p role="note">適用補填に見込額が含まれています。</p>
@endif
