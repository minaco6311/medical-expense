{{-- 集計表。$rows, $columns: [表示名 => キー], $caption --}}
<table>
    <caption>{{ $caption }}</caption>
    <thead>
        <tr>
            @foreach ($columns as $label => $key)
                <th scope="col">{{ $label }}</th>
            @endforeach
            <th scope="col">件数</th><th scope="col">支払総額</th><th scope="col">対象額</th><th scope="col">対象外額</th><th scope="col">適用補填</th><th scope="col">差引対象医療費</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($rows as $row)
            <tr>
                @foreach ($columns as $label => $key)
                    <th scope="row">
                        @if ($label === '家族')
                            <x-family-label :name="$row[$key]" :color="$row['family_color'] ?? null" />
                        @else
                            {{ $row[$key] }}
                        @endif
                    </th>
                @endforeach
                <td>{{ number_format($row['count']) }}</td>
                <td>{{ number_format($row['paid']) }}円</td>
                <td>{{ number_format($row['eligible']) }}円</td>
                <td>{{ number_format($row['excluded']) }}円</td>
                <td>{{ number_format($row['applied']) }}円</td>
                <td>{{ number_format($row['net']) }}円</td>
            </tr>
        @empty
            <tr><td colspan="{{ count($columns) + 6 }}">該当する記録はありません。</td></tr>
        @endforelse
    </tbody>
</table>
