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
    $selectedFamily = $field('family_member_id', $effective['family_member_id']);
    $selectedProvider = $field('medical_provider_id', $effective['medical_provider_id']);
    $newProviderName = (string) $field('new_provider_name', blank($selectedProvider) ? $suggestions['newProvider']['name'] : '');
    $newProviderType = (string) $field('new_provider_type', $suggestions['newProvider']['type']);
    $paidOn = $field('paid_on', $effective['paid_on']);
    $paidAmount = $field('paid_amount', $effective['paid_amount']);
    $review = [
        'provider' => blank($selectedProvider) && blank($newProviderName),
        'patient' => blank($selectedFamily),
        'date' => blank($paidOn) || (count($candidates['date']) > 1 && $expense->paid_on === null && ! session()->hasOldInput('paid_on')),
        'amount' => blank($paidAmount) || ($suggestions['amountRequiresReview'] && $expense->paid_amount === null
            && (string) $paidAmount === (string) ($candidates['amount'][0] ?? '')),
        'category' => ! $excluded && $selectedCategories === [],
    ];
    $candidateDetails = [
        'provider' => ['医療機関名', $candidates['provider'], 'medical_provider_id-select', '医療機関を選ぶ'],
        'patient' => ['医療を受けた人の氏名', $candidates['patient'], 'family_member_id-select', '家族を選ぶ'],
        'date' => ['支払日', $candidates['date'], 'paid_on', '支払日を確認する'],
        'amount' => ['支払金額', array_map(fn ($a) => number_format($a).'円', $candidates['amount']), 'paid_amount', '支払額を確認する'],
        'category' => ['医療費の区分', array_map(fn ($key) => $categoryLabels[$key], $candidates['category']), 'receipt-category-treatment', '区分を選ぶ'],
    ];
    $direction = old('transit_direction', $expense->transit_direction?->value);
@endphp
<x-layout title="下書きの確認">
    <h1>下書きの確認 #{{ $draft->id }}</h1>
    <p class="page-back"><a class="button button-back" href="{{ route('drafts.index') }}"><x-ui-icon name="arrow-left" />取り込み画面へ戻る</a></p>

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
                            <button class="button-secondary" type="submit"><x-ui-icon name="refresh" />読み取り直し</button>
                        </form>
                    @endif
                    <details @if ($errors->has('receipt') || session('replace_confirmations')) open @endif>
                        <summary class="button button-secondary"><x-ui-icon name="camera" />{{ $receipt ? '画像の差し替え' : '画像を追加' }}</summary>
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
                        <p>抽出できた項目 {{ count(array_filter(array_column($candidateDetails, 1))) }}/{{ count($candidateDetails) }}。画像と見比べて確認してください。</p>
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
                    @foreach ($candidateDetails as $key => [$label, $values, $target, $action])
                        @php($needsReview = $unconfirmed && $review[$key])
                        <div data-review-summary="{{ $key }}" @if ($needsReview) data-needs-review @endif>
                            <dt>{{ $label }}</dt>
                            <dd>
                                @if ($values)
                                    {{ implode(' / ', $values) }}
                                @endif
                                @if ($unconfirmed)
                                    <a class="receipt-review-jump" href="#{{ $target }}" @if (! $needsReview) hidden @endif>
                                        <span class="receipt-review-badge">要確認</span> {{ $action }}
                                    </a>
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </section>

            @if ($unconfirmed)
                <section class="app-panel" aria-labelledby="form-heading">
                    <h2 id="form-heading">内容の確認・修正</h2>
                    <p data-review-note @if (! in_array(true, $review, true)) hidden @endif>
                        ピンクの欄は要確認です。読み取れなかった項目は入力し、入力済みの候補は画像と照合してください。
                    </p>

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

                    <form method="POST" action="{{ route('drafts.confirm', $draft) }}" data-receipt-review-form>
                        @csrf

                        <div class="receipt-review-field" data-review-field="patient" @if ($review['patient']) data-needs-review @endif>
                            <x-master-select kind="family" name="family_member_id" label="家族"
                                             :selected="$selectedFamily" />
                            @if ($candidates['patient'] && $suggestions['families'] === [])
                                <p><small>氏名の候補に一致する家族が登録されていません。既存の家族を選ぶか、<a href="{{ route('family-members.create') }}">家族を登録</a>してください。</small></p>
                            @elseif (count($suggestions['families']) > 1)
                                <p class="receipt-check">一致する家族が複数あります。画像を見て選んでください。</p>
                            @endif
                        </div>

                        <div class="receipt-review-field" data-review-field="provider" @if ($review['provider']) data-needs-review @endif>
                            <x-master-select kind="provider" name="medical_provider_id" label="医療機関・交通機関（交通費は交通機関）"
                                             :selected="$selectedProvider" />
                            @if (count($suggestions['providers']) > 1)
                                <p class="receipt-check">一致する医療機関が複数あります。画像を見て選んでください。</p>
                            @elseif ($suggestions['possibleProviders'] && blank($selectedProvider))
                                <p><small>名前が似ている登録: {{ implode('、', array_map(fn ($provider) => $provider->name, $suggestions['possibleProviders'])) }}。同じ医療機関なら上の一覧から選んでください。</small></p>
                            @elseif ($candidates['provider'] && $suggestions['providers'] === [] && blank($selectedProvider))
                                <p><small>読み取った医療機関名に一致する登録がありません。下の名前を確認すると、確定と同時に新しく登録します。</small></p>
                            @endif

                            {{-- 未登録の医療機関・薬局は、ここに名称を入力すると「確認して確定」と同時に登録される。 --}}
                            <div class="receipt-new-provider" data-new-provider>
                                <label for="new_provider_name">一覧にない場合：医療機関・薬局の名前を入力</label>
                                <input id="new_provider_name" name="new_provider_name" type="text" maxlength="100" autocomplete="off"
                                       value="{{ $newProviderName }}" placeholder="例：〇〇クリニック、〇〇薬局 △△店"
                                       aria-describedby="new-provider-help">
                                <div class="receipt-new-provider-type" data-new-provider-type @if (blank($newProviderName)) hidden @endif>
                                    <label for="new_provider_type">種別</label>
                                    <select id="new_provider_type" name="new_provider_type">
                                        @foreach (\App\Services\Receipts\Drafts\ReceiptDraftReview::NEW_PROVIDER_TYPES as $type)
                                            <option value="{{ $type }}" @selected($newProviderType === $type)>{{ \App\Enums\MedicalProviderType::from($type)->label() }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <p id="new-provider-help" class="receipt-new-provider-note" data-new-provider-note @if (blank($newProviderName) || filled($selectedProvider)) hidden @endif>
                                    <span class="receipt-new-badge">新規登録</span>
                                    「確認して確定」で、この名前を医療機関として登録し、この医療費に使います。同じ名前の登録があればそれを使います。
                                </p>
                                @if (filled($newProviderName) && blank(old('new_provider_name')) && $suggestions['newProvider']['name'] === $newProviderName)
                                    <p><small>読み取った名前です。画像と違う場合は書き直してください。</small></p>
                                @endif
                            </div>
                        </div>

                        <div class="receipt-payment-fields">
                            <div class="receipt-review-field" data-review-field="date" @if ($review['date']) data-needs-review @endif>
                                <label for="paid_on">通院日（支払日）</label>
                                <input id="paid_on" name="paid_on" type="date" list="date-candidates" value="{{ $paidOn }}">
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

                            <div class="receipt-review-field" data-review-field="amount" @if ($review['amount']) data-needs-review @endif>
                                <label for="paid_amount">支払額（円）</label>
                                <input id="paid_amount" name="paid_amount" type="text" inputmode="numeric" autocomplete="off" list="amount-candidates"
                                       value="{{ $paidAmount }}">
                                <datalist id="amount-candidates">
                                    @foreach ($candidates['amount'] as $amount)
                                        <option value="{{ $amount }}"></option>
                                    @endforeach
                                </datalist>
                                @if ($suggestions['amountRequiresReview'])
                                    <p><small>画像の領収額と照合してください。</small></p>
                                @endif
                                @if (count($candidates['amount']) > 1)
                                    <div class="receipt-image-actions" aria-label="支払額の候補">
                                        @foreach ($candidates['amount'] as $value)
                                            <button type="button" class="button-secondary" data-ocr-fill="paid_amount" data-value="{{ $value }}">{{ number_format($value).'円' }}</button>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        </div>

                        <fieldset class="receipt-review-field" data-review-field="category" @if ($review['category']) data-needs-review @endif>
                            <legend>区分</legend>
                            @foreach (\App\Enums\ExpenseCategory::options() as $value => $label)
                                <label>
                                    <input id="receipt-category-{{ $value }}" type="checkbox" name="categories[]" value="{{ $value }}" @checked(in_array($value, $selectedCategories, true))>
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

                        <div class="button-row button-row-mobile-fill receipt-review-submit">
                            <button type="submit" name="action" value="confirm" class="receipt-confirm-button"><x-ui-icon name="check" />確認して確定</button>
                            <button type="submit" name="action" value="save" class="button-secondary">下書きとして保存</button>
                        </div>
                    </form>
                </section>
            @else
                <p>この記録は確定済みです。</p>
                <p><a class="button button-secondary" href="{{ route('expenses.show', $expense) }}">記録を見る<x-ui-icon name="chevron-right" /></a></p>
            @endif
        </div>
    </div>
</x-layout>
