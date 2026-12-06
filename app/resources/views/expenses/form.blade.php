{{-- 医療費・交通費の追加／編集。$expense, $requestId(新規のみ), $filedYears --}}
@php
    $oldField = fn (string $name, mixed $default = null) => is_array($value = old($name, $default)) ? $default : $value;
    $editing = $expense->exists;
    $kind = $oldField('kind', $expense->kind->value);
    $defaultCategories = (! $editing && $kind === 'transit') ? ['other'] : [];
    $selectedCategories = (array) old('categories', $expense->categories ?? $defaultCategories);
    $excluded = (bool) $oldField('excluded', $expense->excluded);
    $filed = $editing && $expense->year() !== null && in_array($expense->year(), $filedYears, true);
    $title = $expense->kind->label().($editing ? 'の編集' : 'の追加');
@endphp
<x-layout :title="$title">
    <h1>{{ $title }}</h1>

    <p class="page-back"><a class="button button-back" href="{{ route('expenses.index') }}"><x-ui-icon name="arrow-left" />一覧へ戻る</a></p>

    @if ($filed)
        <p role="note">この記録は申告済みの{{ $expense->year() }}年のものです。変更するときは確認が必要です。</p>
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

    <form class="app-panel record-form" method="POST" action="{{ $editing ? route('expenses.update', $expense) : route('expenses.store') }}">
        @csrf
        @if ($editing)
            @method('PUT')
        @else
            <input type="hidden" name="request_id" value="{{ $oldField('request_id', $requestId) }}">
        @endif

        <fieldset>
            <legend>種別</legend>
            @foreach (\App\Enums\ExpenseKind::options() as $value => $label)
                <label>
                    <input type="radio" name="kind" value="{{ $value }}" @checked($kind === $value)>
                    {{ $label }}
                </label>
            @endforeach
        </fieldset>

        <x-master-select kind="family" name="family_member_id" label="家族"
                         :selected="old('family_member_id', $expense->family_member_id)" />

        <x-master-select kind="provider" name="medical_provider_id" label="医療機関・交通機関（交通費は交通機関）"
                         :selected="old('medical_provider_id', $expense->medical_provider_id)" />

        <div>
            <label for="paid_on">通院日</label>
            <input id="paid_on" name="paid_on" type="date" value="{{ $oldField('paid_on', $expense->paid_on?->format('Y-m-d')) }}">
        </div>

        <div>
            <label for="paid_amount">支払額（円）</label>
            <input id="paid_amount" name="paid_amount" type="text" inputmode="numeric" autocomplete="off"
                   value="{{ $oldField('paid_amount', $expense->paid_amount) }}">
            <p><small>整数の円で入力します（カンマは省略できます）。0円または1,000万円以上は確認が必要です。</small></p>
        </div>

        <div>
            <input type="hidden" name="excluded" value="0">
            <label>
                <input type="checkbox" name="excluded" value="1" @checked($excluded)>
                医療費控除の対象外にする（対象額は0円になります）
            </label>
        </div>

        <div>
            <label for="eligible_amount">対象額（円）</label>
            <input id="eligible_amount" name="eligible_amount" type="text" inputmode="numeric" autocomplete="off"
                   value="{{ $oldField('eligible_amount', $expense->eligible_amount) }}">
            <p><small>空欄の場合は支払額と同じになります。支払額以下で入力してください。</small></p>
        </div>

        <fieldset>
            <legend>区分（対象の記録で確定する場合は必須）</legend>
            @foreach (\App\Enums\ExpenseCategory::options() as $value => $label)
                <label>
                    <input type="checkbox" name="categories[]" value="{{ $value }}" @checked(in_array($value, $selectedCategories, true))>
                    {{ $label }}
                </label>
            @endforeach
        </fieldset>

        <fieldset>
            <legend>交通費の項目（種別が交通費のとき）</legend>
            <div>
                <label for="transit_route">区間（例: 自宅駅〜病院最寄り駅）</label>
                <input id="transit_route" name="transit_route" type="text" maxlength="255"
                       value="{{ $oldField('transit_route', $expense->transit_route) }}">
            </div>
            <div>
                @php($direction = old('transit_direction', $expense->transit_direction?->value))
                @foreach (\App\Enums\TransitDirection::options() as $value => $label)
                    <label>
                        <input type="radio" name="transit_direction" value="{{ $value }}" @checked($direction === $value)>
                        {{ $label }}
                    </label>
                @endforeach
            </div>
        </fieldset>

        <div>
            <label for="notes">備考</label>
            <textarea id="notes" name="notes" rows="3" maxlength="1000">{{ $oldField('notes', $expense->notes) }}</textarea>
        </div>

        @include('expenses._confirmations', ['messages' => session('confirmations', [])])

        <div class="button-row button-row-mobile-fill">
        @if (! $editing || $expense->isDraft())
            <button type="submit" name="status" value="draft" class="button-secondary">下書きとして保存</button>
        @endif
        <button type="submit" name="status" value="confirmed"><x-ui-icon name="check" />{{ $editing && ! $expense->isDraft() ? '更新する' : '確定して保存' }}</button>
        </div>
    </form>

    @if ($editing)
        @include('expenses._receipt')

        <section>
            <h2>ゴミ箱へ移す</h2>
            <p>ゴミ箱に移した記録は一覧や集計に含まれません。ゴミ箱から復元できます。</p>
            <form method="POST" action="{{ route('expenses.destroy', $expense) }}">
                @csrf
                @method('DELETE')
                @if ($filed)
                    <label>
                        <input type="checkbox" name="confirm[filed_year]" value="1" required>
                        申告済みの{{ $expense->year() }}年の記録であることを確認しました
                    </label>
                @endif
                <button type="submit" class="button-danger-outline"><x-ui-icon name="trash" />ゴミ箱へ移す</button>
            </form>
        </section>
    @endif
</x-layout>
