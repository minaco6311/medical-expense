<x-layout title="集計" :report-year="$year">
    <div class="excel-entry">
        <h1>{{ $year }}年の集計</h1>
        <x-excel-link :year="$year">Excelに出力する</x-excel-link>
    </div>
    <p>Excelには、{{ $year }}年の確定済みで控除対象の記録全体を出力します。絞り込みはこの画面の集計に適用します。</p>

    @php($f = $summary['filters'])
    <form method="GET" action="{{ route('summary.index') }}" role="search">
        <fieldset class="filter-grid">
            <legend>絞り込み</legend>
            <div>
                <label for="summary-year">年</label>
                <select id="summary-year" name="year">
                    @foreach ($years as $y)
                        <option value="{{ $y }}" @selected($y === $year)>{{ $y }}年</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="summary-month">月</label>
                <select id="summary-month" name="month">
                    <option value="">すべて</option>
                    @foreach (range(1, 12) as $m)
                        <option value="{{ $m }}" @selected(($f['month'] ?? '') === (string) $m)>{{ $m }}月</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="summary-family_member_id">家族</label>
                <div class="family-select-control">
                    <select id="summary-family_member_id" name="family_member_id" data-family-select="summary-family-color">
                        <option value="">すべて</option>
                        @foreach ($members as $member)
                            <option value="{{ $member->id }}" @selected(($f['family_member_id'] ?? '') === (string) $member->id)
                                    data-family-color="{{ \App\Models\FamilyMember::displayColor($member->color) }}">{{ $member->name }}</option>
                        @endforeach
                    </select>
                    <span id="summary-family-color" class="family-color-dot" aria-hidden="true" hidden></span>
                </div>
            </div>
            <div>
                <label for="summary-medical_provider_id">医療機関・交通機関</label>
                <select id="summary-medical_provider_id" name="medical_provider_id">
                    <option value="">すべて</option>
                    @foreach ($providers as $provider)
                        <option value="{{ $provider->id }}" @selected(($f['medical_provider_id'] ?? '') === (string) $provider->id)>{{ $provider->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="summary-category">区分</label>
                <select id="summary-category" name="category">
                    <option value="">すべて</option>
                    @foreach (\App\Enums\ExpenseCategory::options() as $value => $label)
                        <option value="{{ $value }}" @selected(($f['category'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="filter-actions">
<button type="submit">集計する</button>
            <a class="button button-secondary" href="{{ route('summary.index') }}"><x-ui-icon name="x" />条件をクリア</a>
        </div>
        </fieldset>
    </form>

    @if ($summary['errors']->isNotEmpty())
        <div role="alert">
            <ul>@foreach ($summary['errors']->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </div>
    @endif

    @include('summary._warnings')
    <p>確定済みで、ゴミ箱に入っていない記録だけを集計しています。下書きは含みません。</p>

    @include('summary._money', ['t' => $summary['totals']])

    @include('summary._table', ['caption' => '家族別', 'rows' => $summary['by_family'], 'columns' => ['家族' => 'name']])
    @include('summary._table', ['caption' => '医療機関別', 'rows' => $summary['by_provider'], 'columns' => ['医療機関・交通機関' => 'name']])
    @include('summary._table', ['caption' => '家族×医療機関', 'rows' => $summary['by_family_provider'], 'columns' => ['家族' => 'family_member', '医療機関・交通機関' => 'medical_provider']])
    @include('summary._table', ['caption' => '区分別', 'rows' => $summary['by_category'], 'columns' => ['区分' => 'label']])
    <p>{{ $summary['category_overlap_note'] }}</p>

    @include('summary._chart')

    <section class="app-panel excel-entry" aria-labelledby="export-heading">
        <div>
            <h2 id="export-heading">確定申告の準備</h2>
            <p>{{ $year }}年の確定済みで控除対象の記録全体を出力します。</p>
        </div>
        <x-excel-link :year="$year">Excelに出力する</x-excel-link>
    </section>
</x-layout>
