{{-- 検索フォーム。$search, $action, $members, $providers --}}
@php($f = $search->filters)
<form method="GET" action="{{ $action }}" role="search">
    <fieldset class="filter-grid">
        <legend>絞り込み</legend>

        <label>通院日（開始） <input type="date" name="from" value="{{ $f['from'] }}"></label>
        <label>通院日（終了） <input type="date" name="to" value="{{ $f['to'] }}"></label>
        <label>年 <input type="number" name="year" min="1000" max="9999" value="{{ $f['year'] }}"></label>
        <label>月
            <select name="month">
                <option value="">すべて</option>
                @foreach (range(1, 12) as $m)
                    <option value="{{ $m }}" @selected($f['month'] === (string) $m)>{{ $m }}月</option>
                @endforeach
            </select>
        </label>

        <div>
            <label for="filter-family">家族</label>
            <div class="family-select-control">
                <select id="filter-family" name="family_member_id" data-family-select="filter-family-color">
                    <option value="">すべて</option>
                    @foreach ($members as $member)
                        <option value="{{ $member->id }}" @selected($f['family_member_id'] === (string) $member->id)
                                data-family-color="{{ \App\Models\FamilyMember::displayColor($member->color) }}">{{ $member->name }}{{ $member->isArchived() ? '（アーカイブ済み）' : '' }}</option>
                    @endforeach
                </select>
                <span id="filter-family-color" class="family-color-dot" aria-hidden="true" hidden></span>
            </div>
        </div>
        <label>医療機関・交通機関
            <select name="medical_provider_id">
                <option value="">すべて</option>
                @foreach ($providers as $provider)
                    <option value="{{ $provider->id }}" @selected($f['medical_provider_id'] === (string) $provider->id)>{{ $provider->name }}{{ $provider->isArchived() ? '（アーカイブ済み）' : '' }}</option>
                @endforeach
            </select>
        </label>

        <label>種別
            <select name="kind">
                <option value="">すべて</option>
                @foreach (\App\Enums\ExpenseKind::options() as $value => $label)
                    <option value="{{ $value }}" @selected($f['kind'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label>区分
            <select name="category">
                <option value="">すべて</option>
                @foreach (\App\Enums\ExpenseCategory::options() as $value => $label)
                    <option value="{{ $value }}" @selected($f['category'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label>対象外
            <select name="excluded">
                <option value="">すべて</option>
                <option value="1" @selected($f['excluded'] === '1')>対象外のみ</option>
                <option value="0" @selected($f['excluded'] === '0')>対象のみ</option>
            </select>
        </label>
        <label>状態
            <select name="status">
                <option value="">すべて</option>
                @foreach (\App\Enums\ExpenseStatus::options() as $value => $label)
                    <option value="{{ $value }}" @selected($f['status'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>

        <label class="filter-wide">フリーワード
            <input type="search" name="q" value="{{ $f['q'] }}" maxlength="100" placeholder="備考・区間・家族名・機関名">
        </label>
        <label>並び順
            <select name="sort">
                @foreach (\App\Services\Expenses\ExpenseSearch::SORTS as $value => $sort)
                    <option value="{{ $value }}" @selected($search->sort === $value)>{{ $sort[2] }}</option>
                @endforeach
            </select>
        </label>

        <div class="filter-actions">
<button type="submit">検索</button>
        <a class="button button-secondary" href="{{ $action }}"><x-ui-icon name="x" />条件をクリア</a>
        </div>
    </fieldset>
</form>

@if ($search->hasErrors())
    <div role="alert">
        <ul>
            @foreach ($search->errors->all() as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    </div>
@endif
