{{-- 領収書の撮影・取り込みと未確認の下書き一覧。$operationId, $batchMax, $maxBytes, $unconfirmedCount, $drafts --}}
<x-layout title="領収書の取り込み">
    <h1>領収書の取り込み</h1>

    <p role="status">未確認の下書き: {{ $unconfirmedCount }}件</p>

    @if ($errors->any())
        <div role="alert">
            <ul>
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (session('batch_results'))
        <section class="app-panel" aria-labelledby="batch-heading">
            <h2 id="batch-heading">取り込み結果</h2>
            <ul class="receipt-import-results" role="list">
                @foreach (session('batch_results') as $result)
                    <li class="receipt-import-result">
                        <div class="receipt-import-result-info">
                            <p><strong>{{ $result['number'] }}枚目</strong>
                                @if ($result['error'])
                                    取り込めませんでした。
                                @else
                                    {{ $result['created'] ? '下書きを作りました' : '登録済みの下書きです（二重登録はしません）' }}
                                @endif
                            </p>
                            @if ($result['error'])
                                <p>{{ $result['error'] }}</p>
                            @else
                                <p class="receipt-import-progress" role="status" data-draft-state="{{ $result['draft_id'] }}"
                                   @if ($result['pending']) data-ocr-url="{{ route('drafts.run', $result['draft_id']) }}" @endif>{{ $result['state'] }}</p>
                                @if ($result['failed'])
                                    <p>{{ $result['reason'] }} 画像を見ながら手入力できます。</p>
                                @endif
                            @endif
                        </div>
                        @if ($result['error'])
                            <a class="button button-secondary receipt-import-action" href="{{ route('expenses.create') }}">手入力で登録する</a>
                        @else
                            <a class="button receipt-import-action" href="{{ route('drafts.show', $result['draft_id']) }}">
                                内容を確認する
                                <x-ui-icon name="chevron-right" />
                            </a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="app-panel" aria-labelledby="capture-heading">
        <h2 id="capture-heading">撮影・画像の選択</h2>
        <form class="compact-fields" method="POST" action="{{ route('drafts.store') }}" enctype="multipart/form-data">
            @csrf
            <input type="hidden" name="operation_id" value="{{ $operationId }}">

            <div>
                <label for="camera">カメラで撮影する（背面カメラ）</label>
                <input id="camera" name="images[]" type="file" accept="image/jpeg,image/png,image/webp" capture="environment">
            </div>
            <div>
                <label for="library">写真ライブラリ・ファイルから選ぶ（複数可）</label>
                <input id="library" name="images[]" type="file" accept="image/jpeg,image/png,image/webp" multiple>
            </div>
            <p><small>
                一度に{{ $batchMax }}枚まで。1枚の画像につき1件の下書きを作ります（{{ $maxBytes }}まで、JPEG・PNG・WebP）。
                読み取った内容は候補です。画像と見比べて確認するまで確定しません。
                1枚に複数の明細があるときは、1件目を確定してから、元画像を見ながら手入力で別の明細を登録してください。
            </small></p>
            <button type="submit">取り込んで読み取る</button>
        </form>

        <p class="inline-actions">
            <a href="{{ route('expenses.create') }}">医療費を手入力で追加</a> /
            <a href="{{ route('expenses.create', ['kind' => 'transit']) }}">交通費を追加</a>
        </p>
    </section>

    <section class="app-panel" aria-labelledby="pending-heading">
        <h2 id="pending-heading">未確認の下書き（続きから確認する）</h2>
        @forelse ($drafts as $draft)
            @if ($loop->first)
                <ul>
            @endif
            <li>
                <a href="{{ route('drafts.show', $draft) }}">下書き #{{ $draft->id }}</a>
                <span data-draft-state="{{ $draft->id }}">{{ $draft->state->label() }}</span>
                @if ($draft->failureMessage())
                    （{{ $draft->failureMessage() }}）
                @endif
                @if ($draft->medicalExpense->receipt)
                    <a href="{{ route('expenses.receipt.show', $draft->medical_expense_id) }}" target="_blank" rel="noopener noreferrer">画像を開く</a>
                @else
                    <small>画像なし</small>
                @endif
            </li>
            @if ($loop->last)
                </ul>
            @endif
        @empty
            <p>未確認の下書きはありません。</p>
        @endforelse
        @if ($drafts->hasPages())
            <nav aria-label="下書きのページ">
                @if ($drafts->previousPageUrl()) <a href="{{ $drafts->previousPageUrl() }}">前へ</a> @endif
                <span>{{ $drafts->currentPage() }} / {{ $drafts->lastPage() }}</span>
                @if ($drafts->nextPageUrl()) <a href="{{ $drafts->nextPageUrl() }}">次へ</a> @endif
            </nav>
        @endif
    </section>
</x-layout>
