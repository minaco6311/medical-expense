{{-- 家族・医療機関の一覧（$prefix: ルート接頭辞, $label: 種別名） --}}
<x-layout :title="$label.'の一覧'">
    <h1>{{ $label }}の一覧</h1>

    <p><a href="{{ route($prefix.'.create') }}">{{ $label }}を追加</a></p>

    <form method="GET" action="{{ route($prefix.'.index') }}" role="search">
        <label>
            名前で検索
            <input type="search" name="q" value="{{ $term }}" maxlength="100"
                   placeholder="全角・半角や大文字・小文字、空白の違いは区別しません">
        </label>
        <label>
            表示
            <select name="status">
                <option value="active" @selected($status === 'active')>使用中</option>
                <option value="archived" @selected($status === 'archived')>アーカイブ済み</option>
                <option value="all" @selected($status === 'all')>すべて</option>
            </select>
        </label>
        <button type="submit">検索</button>
    </form>

    @if ($records->isEmpty())
        <p>{{ $term !== '' ? '該当する'.$label.'はありません。' : '登録されている'.$label.'はありません。' }}</p>
    @else
        <table>
            <thead>
                <tr>
                    <th scope="col">名前</th>
                    <th scope="col">Excel用名称</th>
                    <th scope="col">{{ $prefix === 'family-members' ? '表示色' : '種別' }}</th>
                    <th scope="col">状態</th>
                    <th scope="col">操作</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($records as $record)
                    <tr>
                        <td>{{ $record->name }}</td>
                        <td>{{ $record->excel_name ?? '（名前と同じ）' }}</td>
                        <td>@include($prefix.'._summary', ['record' => $record])</td>
                        <td>{{ $record->isArchived() ? 'アーカイブ済み' : '使用中' }}</td>
                        <td>
                            <a href="{{ route($prefix.'.edit', $record) }}">編集</a>
                            @if ($record->isArchived())
                                <form method="POST" action="{{ route($prefix.'.unarchive', $record) }}">
                                    @csrf
                                    <button type="submit">アーカイブ解除</button>
                                </form>
                            @else
                                <form method="POST" action="{{ route($prefix.'.archive', $record) }}">
                                    @csrf
                                    <button type="submit">アーカイブ</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @if ($records->hasPages())
            <nav aria-label="ページ送り">
                @unless ($records->onFirstPage())
                    <a href="{{ $records->previousPageUrl() }}" rel="prev">前へ</a>
                @endunless
                <span>{{ $records->currentPage() }} / {{ $records->lastPage() }} ページ（全{{ $records->total() }}件）</span>
                @if ($records->hasMorePages())
                    <a href="{{ $records->nextPageUrl() }}" rel="next">次へ</a>
                @endif
            </nav>
        @endif
    @endif
</x-layout>
