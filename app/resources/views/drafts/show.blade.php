{{-- OCR 下書きの確認。$draft, $expense, $receipt, $suggestions, $effective, $duplicates, $maxBytes --}}
@php
    $field = fn (string $name, mixed $default = null) => is_array($value = old($name, $default)) ? $default : $value;
    $candidates = $suggestions['candidates'];
    $unconfirmed = $expense->isDraft();
    $kind = $field('kind', $expense->kind->value);
    $excluded = (bool) $field('excluded', $expense->excluded);
    $selectedCategories = (array) old('categories', $expense->categories ?? ['treatment']);
    $direction = old('transit_direction', $expense->transit_direction?->value);
@endphp
<x-layout title="下書きの確認">
    <h1>下書きの確認 #{{ $draft->id }}</h1>
    <p><a href="{{ route('drafts.index') }}">取り込み画面へ戻る</a></p>

    @if ($errors->any())
        <div role="alert">
            <ul>
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <section aria-labelledby="image-heading">
        <h2 id="image-heading">領収書の画像</h2>
        @if ($receipt)
            <p>
                <a href="{{ route('expenses.receipt.show', $expense) }}" target="_blank" rel="noopener noreferrer">
                    <img src="{{ route('expenses.receipt.preview', $expense) }}"
                         alt="領収書の画像（クリックで原寸に拡大）" style="max-width: 100%; height: auto;">
                </a>
            </p>
            <p><a href="{{ route('expenses.receipt.show', $expense) }}" target="_blank" rel="noopener noreferrer">画像を拡大して開く</a></p>
        @endif

        @if ($unconfirmed)
            <form method="POST" action="{{ route('drafts.replace', $draft) }}" enctype="multipart/form-data">
                @csrf
                <label for="receipt">画像を差し替える（差し替えると読み取りをやり直します）</label>
                <input id="receipt" name="receipt" type="file" accept="image/jpeg,image/png,image/webp" required>
                <small>JPEG・PNG・WebP（{{ $maxBytes }}まで）</small>
                @include('expenses._confirmations', ['messages' => session('replace_confirmations', [])])
                <button type="submit">差し替える</button>
            </form>
        @endif
    </section>

    <section aria-labelledby="ocr-heading">
        <h2 id="ocr-heading">読み取り結果: {{ $draft->state->label() }}</h2>

        @if ($draft->state === \App\Enums\DraftState::Completed && $draft->receipt_uuid !== $receipt?->uuid)
            <p role="status">画像が変更されました。最新の画像を読み取り直してください。</p>
        @endif
        @if ($draft->failureMessage())
            <p role="alert">{{ $draft->failureMessage() }} 画像を見ながら、下の欄に手入力で登録できます。</p>
        @endif
        @if ($draft->state === \App\Enums\DraftState::Processing)
            <p>読み取り中です。しばらくしてからこの画面を開き直してください（止まったままの場合は自動で回復します）。</p>
        @endif

        @if ($unconfirmed && $draft->state !== \App\Enums\DraftState::Processing)
            <form method="POST" action="{{ route('drafts.retry', $draft) }}">
                @csrf
                <button type="submit">読み取りをやり直す</button>
            </form>
        @endif

        @if ($draft->state === \App\Enums\DraftState::Completed)
            <ul>
                <li>医療機関の候補: {{ $candidates['provider'] ? implode(' / ', $candidates['provider']) : 'なし' }}</li>
                <li>氏名の候補: {{ $candidates['patient'] ? implode(' / ', $candidates['patient']) : 'なし' }}</li>
                <li>支払日の候補: {{ $candidates['date'] ? implode(' / ', $candidates['date']) : 'なし' }}</li>
                <li>支払額の候補: {{ $candidates['amount'] ? implode(' / ', array_map(fn ($a) => number_format($a).'円', $candidates['amount'])) : 'なし' }}</li>
            </ul>
            <p><small>点数・総医療費・預り金・お釣りは支払額の候補から除いています。</small></p>
            @if ($suggestions['missing'] !== [])
                <p role="note">読み取れなかった項目: {{ implode('、', $suggestions['missing']) }}。画像を見て入力してください。</p>
            @endif
            @if ($candidates['patient'] && $suggestions['families'] === [])
                <p role="note">氏名の候補に一致する家族が登録されていません。<a href="{{ route('family-members.create') }}">家族を登録</a>するか、下で選んでください。</p>
            @endif
            @if ($candidates['provider'] && $suggestions['providers'] === [])
                <p role="note">医療機関の候補に一致する登録がありません。<a href="{{ route('medical-providers.create') }}">医療機関を登録</a>するか、下で選んでください。</p>
            @endif
            @if (count($candidates['amount']) > 1 || count($candidates['date']) > 1)
                <p role="note">支払額または日付の候補が複数あります。画像と見比べて正しいものを選んでください。</p>
            @endif
        @endif
    </section>

    @if ($unconfirmed)
        <section aria-labelledby="form-heading">
            <h2 id="form-heading">内容の確認・修正</h2>

            @if ($duplicates !== [])
                <div role="note">
                    <p>重複の可能性があります。</p>
                    <ul>
                        @foreach ($duplicates as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                    <p>別件の領収書の場合は、確定のときに確認にチェックすれば登録できます。</p>
                </div>
            @endif

            <p><small>1枚の画像に複数の明細があるときは、この下書きに1件目を入力して確定し、元画像を見ながら
                <a href="{{ route('expenses.create') }}">手入力で別の明細を追加</a>してください。</small></p>

            <form method="POST" action="{{ route('drafts.confirm', $draft) }}">
                @csrf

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
                                 :selected="old('family_member_id', $effective['family_member_id'])" />

                <x-master-select kind="provider" name="medical_provider_id" label="医療機関・交通機関（交通費は交通機関）"
                                 :selected="old('medical_provider_id', $effective['medical_provider_id'])" />

                <div>
                    <label for="paid_on">通院日（支払日）</label>
                    <input id="paid_on" name="paid_on" type="date" list="date-candidates" value="{{ $field('paid_on', $effective['paid_on']) }}">
                    <datalist id="date-candidates">
                        @foreach ($candidates['date'] as $date)
                            <option value="{{ $date }}"></option>
                        @endforeach
                    </datalist>
                </div>

                <div>
                    <label for="paid_amount">支払額（円）</label>
                    <input id="paid_amount" name="paid_amount" type="text" inputmode="numeric" autocomplete="off" list="amount-candidates"
                           value="{{ $field('paid_amount', $effective['paid_amount']) }}">
                    <datalist id="amount-candidates">
                        @foreach ($candidates['amount'] as $amount)
                            <option value="{{ $amount }}"></option>
                        @endforeach
                    </datalist>
                </div>

                <div>
                    <input type="hidden" name="excluded" value="0">
                    <label>
                        <input type="checkbox" name="excluded" value="1" @checked($excluded)>
                        医療費控除の対象外にする
                    </label>
                </div>

                <div>
                    <label for="eligible_amount">控除対象額（円）</label>
                    <input id="eligible_amount" name="eligible_amount" type="text" inputmode="numeric"
                           value="{{ $field('eligible_amount', $expense->eligible_amount) }}">
                    <p><small>空欄の場合は支払額を使います。</small></p>
                </div>

                <fieldset>
                    <legend>区分</legend>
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
                        <label for="transit_route">区間</label>
                        <input id="transit_route" name="transit_route" type="text" maxlength="255"
                               value="{{ $field('transit_route', $expense->transit_route) }}">
                    </div>
                    <div>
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
                    <textarea id="notes" name="notes" rows="3" maxlength="1000">{{ $field('notes', $expense->notes) }}</textarea>
                </div>

                @include('expenses._confirmations', ['messages' => session('confirmations', [])])

                <p>
                    <label>
                        <input type="checkbox" name="reviewed" value="1">
                        領収書の画像と見比べて、上の内容を確認しました（チェックしないと確定できません）
                    </label>
                </p>

                <button type="submit" name="action" value="save">下書きとして保存</button>
                <button type="submit" name="action" value="confirm">確認して確定</button>
            </form>
        </section>
    @else
        <p>この記録は確定済みです。<a href="{{ route('expenses.show', $expense) }}">記録を見る</a></p>
    @endif
</x-layout>
