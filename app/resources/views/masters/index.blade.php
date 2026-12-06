{{-- 家族・医療機関の一覧（$prefix: ルート接頭辞, $label: 種別名） --}}
<x-layout :title="$label.'の一覧'">
    @php($family = $prefix === 'family-members')

    @if ($family)
        <div class="family-list-header">
            <h1>家族の一覧</h1>
            <a class="button button-add" href="{{ route($prefix.'.create') }}"><x-ui-icon name="plus" />家族を追加</a>
        </div>
    @else
        <h1>{{ $label }}の一覧</h1>
        <p><a class="button button-add button-block-mobile" href="{{ route($prefix.'.create') }}"><x-ui-icon name="plus" />{{ $label }}を追加</a></p>
    @endif

    <form method="GET" action="{{ route($prefix.'.index') }}" role="search" @class(['family-list-search'])>
        <label>
            名前で検索
            <input type="search" name="q" value="{{ $term }}" maxlength="100"
                   placeholder="名前を入力" aria-describedby="name-search-help">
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
        <p id="name-search-help"><small>全角・半角、大文字・小文字、空白の違いを区別せずに検索できます。</small></p>
    </form>

    @if ($records->isEmpty())
        <p>{{ $term !== '' ? '該当する'.$label.'はありません。' : '登録されている'.$label.'はありません。' }}</p>
    @else
        <table @if ($family) class="family-list-table" @else class="mobile-record-table" @endif data-fit-table role="table">
            <thead role="rowgroup">
                <tr role="row">
                    <th scope="col" role="columnheader">名前</th>
                    <th scope="col" role="columnheader">Excel用名称</th>
                    <th scope="col" role="columnheader">{{ $family ? '表示色' : '種別' }}</th>
                    <th scope="col" role="columnheader">状態</th>
                    <th scope="col" role="columnheader">操作</th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                @foreach ($records as $record)
                    <tr role="row">
                        <td role="cell" class="family-list-name mobile-row-heading">{{ $record->name }}</td>
                        <td role="cell" class="family-list-excel">
                            @if ($family)<span class="family-list-mobile-label">Excel用名称</span>@endif
                            {{ $record->excel_name ?? '（名前と同じ）' }}
                        </td>
                        <td role="cell" class="family-list-color">@include($prefix.'._summary', ['record' => $record])</td>
                        <td role="cell" class="family-list-state">{{ $record->isArchived() ? 'アーカイブ済み' : '使用中' }}</td>
                        <td role="cell" class="family-list-controls mobile-row-wide">
                            <div @class([$family ? 'family-list-actions' : 'inline-actions button-row'])>
                                <a class="button button-secondary" href="{{ route($prefix.'.edit', $record) }}"><x-ui-icon name="pen" />編集</a>
                                @if ($record->isArchived())
                                    <form method="POST" action="{{ route($prefix.'.unarchive', $record) }}">
                                        @csrf
                                        <button type="submit" class="button-secondary">{{ $family ? '保管を解除' : 'アーカイブ解除' }}</button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route($prefix.'.archive', $record) }}">
                                        @csrf
                                        <button type="submit" class="button-secondary">{{ $family ? '保管' : 'アーカイブ' }}</button>
                                    </form>
                                @endif
                                @unless ($family)
                                    @include('medical-providers._delete', ['record' => $record])
                                @endunless
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @if ($records->hasPages())
            <nav aria-label="ページ送り">
                @unless ($records->onFirstPage())
                    <a class="button button-secondary" href="{{ $records->previousPageUrl() }}" rel="prev">前へ</a>
                @endunless
                <span>{{ $records->currentPage() }} / {{ $records->lastPage() }} ページ（全{{ $records->total() }}件）</span>
                @if ($records->hasMorePages())
                    <a class="button button-secondary" href="{{ $records->nextPageUrl() }}" rel="next">次へ</a>
                @endif
            </nav>
        @endif
    @endif
</x-layout>
