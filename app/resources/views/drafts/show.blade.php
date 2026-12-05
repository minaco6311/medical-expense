{{-- OCR 下書きの確認。$draft, $expense, $receipt, $suggestions, $effective, $duplicates, $maxBytes --}}
@php
    $field = fn (string $name, mixed $default = null) => is_array($value = old($name, $default)) ? $default : $value;
    $candidates = $suggestions['candidates'];
    $unconfirmed = $expense->isDraft();
    $kind = $field('kind', $expense->kind->value);
    $excluded = (bool) $field('excluded', $expense->excluded);
    $selectedCategories = session()->hasOldInput()
        ? (array) old('categories', [])
        : ($expense->categories ?? $suggestions['prefill']['categories']);
    $categoryLabels = \App\Enums\ExpenseCategory::options();
    $candidateDetails = [
        '医療機関名' => $candidates['provider'],
        '医療を受けた人の氏名' => $candidates['patient'],
        '支払日' => $candidates['date'],
        '支払金額' => array_map(fn ($a) => number_format($a).'円', $candidates['amount']),
        '医療費の区分' => array_map(fn ($key) => $categoryLabels[$key], $candidates['category']),
    ];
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

    <div class="receipt-review">
        <aside class="receipt-review-image app-panel" aria-label="領収書の画像">
            @if ($receipt)
                <a class="receipt-preview" href="{{ route('expenses.receipt.show', $expense) }}" target="_blank" rel="noopener noreferrer" aria-label="画像を拡大して開く">
                    <img src="{{ route('expenses.receipt.preview', $expense) }}" alt="領収書のプレビュー">
                    <span>画像を拡大して開く</span>
                </a>
            @else
                <p>領収書の画像はありません。</p>
            @endif

            @if ($unconfirmed)
                <div class="receipt-image-actions">
                    @if ($receipt && $draft->state !== \App\Enums\DraftState::Processing)
                        <form method="POST" action="{{ route('drafts.retry', $draft) }}" data-ocr-action>
                            @csrf
                            <button class="button-secondary" type="submit">読み取り直し</button>
                        </form>
                    @endif
                    <details @if ($errors->has('receipt') || session('replace_confirmations')) open @endif>
                        <summary>{{ $receipt ? '画像の差し替え' : '画像を追加' }}</summary>
                        <form method="POST" action="{{ route('drafts.replace', $draft) }}" enctype="multipart/form-data" data-ocr-action>
                            @csrf
                            <label for="receipt">新しい画像</label>
                            <input id="receipt" name="receipt" type="file" accept="image/jpeg,image/png,image/webp" required>
                            <small>JPEG・PNG・WebP（{{ $maxBytes }}まで）</small>
                            @include('expenses._confirmations', ['messages' => session('replace_confirmations', [])])
                            <button type="submit">{{ $receipt ? '差し替えて読み取る' : '追加して読み取る' }}</button>
                        </form>
                    </details>
                </div>
            @endif
            @if ($receipt)
                @include('expenses._receipt-delete', ['fromDraft' => true])
            @endif
            <p role="status" data-ocr-progress hidden>読み取り中です。しばらくお待ちください。</p>
        </aside>

        <div class="receipt-review-main">
            <section class="app-panel" aria-labelledby="ocr-heading">
                <h2 id="ocr-heading">読み取り結果</h2>
                @if ($draft->state === \App\Enums\DraftState::Completed)
                    @if ($draft->receipt_uuid !== $receipt?->uuid)
                        <p role="status">画像が変更されました。最新の画像を読み取り直してください。</p>
                    @elseif (! $receipt)
                        <p>画像の削除前に読み取った候補です。内容を確認してから登録してください。</p>
                    @else
                        <p>抽出できた項目 {{ count(array_filter($candidateDetails)) }}/{{ count($candidateDetails) }}。画像と見比べて確認してください。</p>
                    @endif
                @else
                    <p role="status">{{ $draft->state->label() }}</p>
                @endif
                @if ($draft->failureMessage())
                    <p role="alert">{{ $draft->failureMessage() }} 画像を見ながら手入力で登録できます。</p>
                @endif
                @if ($draft->state === \App\Enums\DraftState::Processing)
                    <p><a href="{{ route('drafts.show', $draft) }}">読み取り状況を再表示する</a></p>
                @endif

                <dl class="receipt-candidates">
                    @foreach ($candidateDetails as $label => $values)
                        <div>
                            <dt>{{ $label }}</dt>
                            <dd>
                                @if ($values)
                                    {{ implode(' / ', $values) }}
                                @endif
                                @if (count($values) !== 1 || ($label === '医療費の区分' && $suggestions['prefill']['categories'] === [])
                                    || ($label === '支払金額' && $suggestions['amountRequiresReview']))
                                    <span class="receipt-check">要確認</span>
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </section>

            @if ($unconfirmed)
                <section class="app-panel" aria-labelledby="form-heading">
                    <h2 id="form-heading">内容の確認・修正</h2>
                    @if ($suggestions['missing'] !== [])
                        <p role="note">読み取れなかった項目や未選択の項目は要確認です。{{ implode('、', $suggestions['missing']) }}。</p>
                    @endif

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

                    <form method="POST" action="{{ route('drafts.confirm', $draft) }}">
                        @csrf

                        <x-master-select kind="family" name="family_member_id" label="家族"
                                         :selected="old('family_member_id', $effective['family_member_id'])" />
                        @if ($candidates['patient'] && $suggestions['families'] === [])
                            <p><small>氏名の候補に一致する家族が登録されていません。既存の家族を選ぶか、<a href="{{ route('family-members.create') }}">家族を登録</a>してください。</small></p>
                        @elseif (count($suggestions['families']) > 1)
                            <p class="receipt-check">一致する家族が複数あります。画像を見て選んでください。</p>
                        @endif

                        <x-master-select kind="provider" name="medical_provider_id" label="医療機関・交通機関（交通費は交通機関）"
                                         :selected="old('medical_provider_id', $effective['medical_provider_id'])" />
                        @if ($candidates['provider'] && $suggestions['providers'] === [] && $effective['medical_provider_id'] === null)
                            @if ($suggestions['possibleProviders'])
                                <p><small>名前が似ている登録: {{ implode('、', array_map(fn ($provider) => $provider->name, $suggestions['possibleProviders'])) }}。同じ医療機関なら一覧から選んでください。</small></p>
                            @else
                                <p><small>医療機関の候補に一致する登録がありません。</small></p>
                            @endif
                            <p><a class="button button-secondary" href="{{ route('medical-providers.create', ['receipt_draft' => $draft->id]) }}">候補から医療機関を登録</a></p>
                        @elseif (count($suggestions['providers']) > 1)
                            <p class="receipt-check">一致する医療機関が複数あります。画像を見て選んでください。</p>
                        @endif
                        @if (count($candidates['date']) > 1 || count($candidates['amount']) > 1)
                            <p class="receipt-check">支払日または支払額に複数の候補があります。画像を見て確認してください。</p>
                        @endif

                        <div class="receipt-payment-fields">
                            <div>
                                <label for="paid_on">通院日（支払日）</label>
                                <input id="paid_on" name="paid_on" type="date" list="date-candidates" value="{{ $field('paid_on', $effective['paid_on']) }}">
                                <datalist id="date-candidates">
                                    @foreach ($candidates['date'] as $date)
                                        <option value="{{ $date }}"></option>
                                    @endforeach
                                </datalist>
                                @if (count($candidates['date']) > 1)
                                    <div class="receipt-image-actions" aria-label="支払日の候補">
                                        @foreach ($candidates['date'] as $value)
                                            <button type="button" class="button-secondary" data-ocr-fill="paid_on" data-value="{{ $value }}">{{ $value }}</button>
                                        @endforeach
                                    </div>
                                @endif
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
                                @if ($suggestions['amountRequiresReview'])
                                    <p><small>通貨記号付きの金額を候補にしました。画像の領収額と一致する場合は、下の候補を選んでください。</small></p>
                                @endif
                                @if (count($candidates['amount']) > 1 || $suggestions['amountRequiresReview'])
                                    <div class="receipt-image-actions" aria-label="支払額の候補">
                                        @foreach ($candidates['amount'] as $value)
                                            <button type="button" class="button-secondary" data-ocr-fill="paid_amount" data-value="{{ $value }}">{{ number_format($value).'円' }}</button>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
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

                        <details class="receipt-review-details" @if ($kind === 'transit' || $errors->any()) open @endif>
                            <summary>対象外・備考・交通費など</summary>
                            <fieldset>
                                <legend>種別</legend>
                                @foreach (\App\Enums\ExpenseKind::options() as $value => $label)
                                    <label>
                                        <input type="radio" name="kind" value="{{ $value }}" @checked($kind === $value)>
                                        {{ $label }}
                                    </label>
                                @endforeach
                            </fieldset>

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

                            <p><small>1枚の画像に複数の明細があるときは、この下書きに1件目を入力して確定し、元画像を見ながら
                        <a href="{{ route('expenses.create') }}">手入力で別の明細を追加</a>してください。</small></p>
                        </details>

                        @include('expenses._confirmations', ['messages' => session('confirmations', [])])

                        <p>
                            <label>
                                <input type="checkbox" name="reviewed" value="1">
                                {{ $receipt
                                    ? '領収書の画像と見比べて、上の内容を確認しました（チェックしないと確定できません）'
                                    : '日付や支払額など、上の内容を確認しました（チェックしないと確定できません）' }}
                            </label>
                        </p>

                        <div class="receipt-image-actions">
                            <button type="submit" name="action" value="save" class="button-secondary">下書きとして保存</button>
                            <button type="submit" name="action" value="confirm">確認して確定</button>
                        </div>
                    </form>
                </section>
            @else
                <p>この記録は確定済みです。<a href="{{ route('expenses.show', $expense) }}">記録を見る</a></p>
            @endif
        </div>
    </div>
</x-layout>
