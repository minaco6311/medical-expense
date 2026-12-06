{{-- 家族・医療機関の追加／編集フォーム（$prefix: ルート接頭辞, $label: 種別名, $record: モデル） --}}
@php
    $editing = $record->exists;
    $duplicates = session('duplicate_candidates', []);
@endphp
<x-layout :title="$label.($editing ? 'の編集' : 'の追加')">
    <h1>{{ $label }}{{ $editing ? 'の編集' : 'の追加' }}</h1>

    @isset($receiptDraft)
        <p class="page-back"><a class="button button-back" href="{{ route('drafts.show', $receiptDraft) }}"><x-ui-icon name="arrow-left" />領収書の確認へ戻る</a></p>
    @else
        <p class="page-back"><a class="button button-back" href="{{ route($prefix.'.index') }}"><x-ui-icon name="arrow-left" />{{ $label }}の一覧へ戻る</a></p>
    @endisset

    @if ($editing && $record->isArchived())
        <p role="note">この{{ $label }}はアーカイブ済みです。新しい記録の選択肢には表示されませんが、過去の記録からは参照できます。</p>
    @endif

    @if ($errors->any())
        <div role="alert">
            <ul>
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form class="app-panel record-form" method="POST"
          action="{{ $editing ? route($prefix.'.update', $record) : route($prefix.'.store') }}"
          data-duplicate-check="{{ route($prefix.'.candidates') }}"
          @if ($editing) data-current-id="{{ $record->getKey() }}" @endif>
        @csrf
        @isset($receiptDraft)
            <input type="hidden" name="receipt_draft" value="{{ $receiptDraft->id }}">
        @endisset
        @if ($editing)
            @method('PUT')
        @endif

        <div>
            <label for="name">名前（必須）</label>
            <input id="name" name="name" type="text" required maxlength="100" autocomplete="off"
                   value="{{ old('name', $record->name) }}" data-duplicate-input>
            @if ($editing)
                <p><small>名前を変更すると、過去の記録にも新しい名前で表示されます。</small></p>
            @endif
            <div data-duplicate-hint aria-live="polite" hidden></div>
        </div>

        <div>
            <label for="excel_name">Excel用名称（任意）</label>
            <input id="excel_name" name="excel_name" type="text" maxlength="255"
                   value="{{ old('excel_name', $record->excel_name) }}">
            <p><small>Excel 出力で使う名称です。空欄の場合は名前を使います。Excel 側の文字数などの上限は出力時に確認します。</small></p>
        </div>

        @include($prefix.'._fields', ['record' => $record])

        @if ($duplicates !== [])
            <section aria-labelledby="duplicate-heading">
                <h2 id="duplicate-heading">同じ名前の登録候補</h2>
                <p>全角・半角、大文字・小文字、空白の違いを除くと同じ名前の{{ $label }}があります。同じ{{ $label }}であれば、そちらを使ってください。</p>
                <ul>
                    @foreach ($duplicates as $candidate)
                        <li>
                            <a href="{{ $candidate['edit_url'] }}">{{ $candidate['name'] }}</a>
                            {{ $candidate['archived'] ? '（アーカイブ済み）' : '' }}
                        </li>
                    @endforeach
                </ul>
                <label>
                    <input type="checkbox" name="confirm_duplicate" value="{{ session('duplicate_key') }}">
                    上記とは別の{{ $label }}として登録する
                </label>
            </section>
        @endif

        <div class="button-row button-row-mobile-fill">
            <button type="submit"><x-ui-icon name="check" />{{ $editing ? '更新する' : '登録する' }}</button>
        </div>
    </form>

    @if ($editing)
        <section>
            <h2>アーカイブ</h2>
            @if ($record->isArchived())
                <form method="POST" action="{{ route($prefix.'.unarchive', $record) }}">
                    @csrf
                    <button type="submit" class="button-secondary">アーカイブを解除する</button>
                </form>
            @else
                <p>使わなくなった{{ $label }}はアーカイブできます（削除はされず、過去の記録は残ります）。</p>
                <form method="POST" action="{{ route($prefix.'.archive', $record) }}">
                    @csrf
                    <button type="submit" class="button-secondary">アーカイブする</button>
                </form>
            @endif
        </section>

        @if ($prefix === 'medical-providers')
            <section aria-labelledby="delete-heading">
                <h2 id="delete-heading">削除</h2>
                @include('medical-providers._delete', ['record' => $record])
            </section>
        @endif
    @endif
</x-layout>
