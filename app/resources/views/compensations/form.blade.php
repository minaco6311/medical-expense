{{-- 給付の登録／修正。$compensation, $filedYears --}}
@php
    $editing = $compensation->exists;
    $scalar = fn (string $name, mixed $default = null) => is_scalar($v = old($name, $default)) ? $v : $default;
    $year = $scalar('target_year', $compensation->target_year);
    $kind = $scalar('kind', $compensation->kind?->value ?? 'actual');
    $title = $editing ? '給付の修正' : '給付の登録';
@endphp
<x-layout :title="$title">
    <h1>{{ $title }}</h1>
    <p class="page-back"><a class="button button-back" href="{{ route('compensations.index', ['year' => $year]) }}"><x-ui-icon name="arrow-left" />補填の検討へ戻る</a></p>

    @if ($editing && in_array($compensation->target_year, $filedYears, true))
        <p role="note">この給付は申告済みの{{ $compensation->target_year }}年のものです。変更するときは確認が必要です。</p>
    @endif

    @if ($errors->any())
        <div role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
    @endif
    <form class="app-panel record-form" method="POST" action="{{ $editing ? route('compensations.update', $compensation) : route('compensations.store') }}">
        @csrf
        @if ($editing) @method('PUT') @endif

        <p><label>対象年（西暦） <input type="number" name="target_year" min="1000" max="9999" required value="{{ $year }}"></label></p>
        <fieldset>
            <legend>種別</legend>
            @foreach (\App\Enums\CompensationKind::options() as $value => $label)
                <label><input type="radio" name="kind" value="{{ $value }}" @checked($kind === $value)> {{ $label }}</label>
            @endforeach
            <p><small>実額は支払われた金額、見込額はまだ確定していない見込みの金額です。</small></p>
        </fieldset>
        <p><label>金額（円） <input type="number" name="amount" min="0" max="{{ \App\Services\Compensations\CompensationRecorder::MAX_AMOUNT }}" step="1" required value="{{ $scalar('amount', $compensation->amount) }}"></label></p>
        <p><label>備考<br><textarea name="notes" rows="3" maxlength="{{ \App\Services\Compensations\CompensationRecorder::MAX_NOTES_LENGTH }}">{{ $scalar('notes', $compensation->notes) }}</textarea></label></p>

        @if (! $editing)
            <p><small>登録しただけでは記録に配賦されません。登録後の画面で配賦を入力します。</small></p>
        @endif
        @include('expenses._confirmations', ['messages' => session('confirmations', [])])
        <div class="button-row button-row-mobile-fill">
            <button type="submit"><x-ui-icon name="check" />{{ $editing ? '更新する' : '登録する' }}</button>
        </div>
    </form>
</x-layout>
