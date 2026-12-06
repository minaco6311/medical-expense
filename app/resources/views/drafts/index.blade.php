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

            <div class="receipt-camera" data-receipt-camera data-batch-max="{{ $batchMax }}">
                {{-- 対応ブラウザでは getUserMedia で背面カメラを直接起動する。撮影した写真は下の input に入れて従来どおり送信する。 --}}
                <p class="receipt-camera-heading" data-camera-enhanced hidden>カメラで撮影する（背面カメラ）</p>
                <button type="button" class="button receipt-camera-open" data-camera-open hidden>
                    <x-ui-icon name="camera" />
                    <span data-camera-open-label>背面カメラを起動</span>
                </button>
                <p class="receipt-camera-summary" data-camera-summary role="status" aria-live="polite" hidden></p>
                <button type="button" class="button button-secondary" data-camera-clear hidden>撮影した写真を取り消す</button>

                {{-- getUserMedia を使えない環境では、端末のカメラアプリを開く input をそのまま使う。 --}}
                <div data-camera-native>
                    <label for="camera">カメラで撮影する（背面カメラ）</label>
                    <input id="camera" name="images[]" type="file" accept="image/*" capture="environment">
                </div>

                <dialog class="receipt-camera-dialog" data-camera-dialog aria-labelledby="camera-dialog-title">
                    <div class="receipt-camera-frame">
                        <h2 id="camera-dialog-title">領収書を撮影</h2>
                        <div class="receipt-camera-stage">
                            <video data-camera-video playsinline muted autoplay aria-label="背面カメラの映像"></video>
                            <canvas data-camera-still role="img" aria-label="撮影した領収書（確認用）" hidden></canvas>
                        </div>
                        <p class="receipt-camera-status" data-camera-status role="status" aria-live="polite"></p>
                        <div class="receipt-camera-actions">
                            <button type="button" class="button" data-camera-shoot disabled>撮影する</button>
                            <button type="button" class="button button-secondary" data-camera-retake hidden>撮り直す</button>
                            <button type="button" class="button" data-camera-use hidden>この写真を使う</button>
                            <button type="button" class="button button-secondary" data-camera-fallback hidden>端末のカメラアプリで撮影</button>
                            <button type="button" class="button button-secondary" data-camera-cancel>キャンセル</button>
                        </div>
                    </div>
                </dialog>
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
            <button type="submit" class="button-block-mobile"><x-ui-icon name="check" />取り込んで読み取る</button>
        </form>

        <div class="button-row button-row-mobile-split">
            <a class="button button-secondary" href="{{ route('expenses.create') }}"><x-ui-icon name="pen" />医療費を手入力で追加</a>
            <a class="button button-secondary" href="{{ route('expenses.create', ['kind' => 'transit']) }}"><x-ui-icon name="train" />交通費を追加</a>
        </div>
    </section>

    <section class="app-panel" aria-labelledby="pending-heading">
        <h2 id="pending-heading">未確認の下書き（続きから確認する）</h2>
        @if (session('draft_trash_status'))
            <p role="status">{{ session('draft_trash_status') }}</p>
        @endif
        <p><a class="button button-secondary" href="{{ route('expenses.trash') }}"><x-ui-icon name="trash" />ゴミ箱を開く</a></p>
        @if ($drafts->isNotEmpty())
            <form id="draft-trash-selection" class="receipt-draft-bulk" method="POST" action="{{ route('drafts.trash.confirm') }}">
                @csrf
                <label class="receipt-draft-select" hidden data-draft-select-page>
                    <input type="checkbox"> このページをすべて選択
                </label>
                <span aria-live="polite" data-draft-selected-count></span>
                <button type="submit" class="button-danger-outline"><x-ui-icon name="trash" />選択した下書きをゴミ箱へ</button>
            </form>
        @endif
        @forelse ($drafts as $draft)
            @if ($loop->first)
                <ul class="receipt-draft-list" role="list">
            @endif
            <li class="receipt-draft-row">
                <div class="receipt-draft-info">
                    <label class="receipt-draft-select">
                        <input type="checkbox" form="draft-trash-selection" name="draft_ids[]" value="{{ $draft->id }}">
                        <span class="visually-hidden">下書き #{{ $draft->id }} を選択</span>
                    </label>
                    <a class="button button-secondary receipt-draft-open" href="{{ route('drafts.show', $draft) }}">下書き #{{ $draft->id }}<x-ui-icon name="chevron-right" /></a>
                    <span data-draft-state="{{ $draft->id }}">{{ $draft->state->label() }}</span>
                    @if ($draft->failureMessage())
                        <small>{{ $draft->failureMessage() }}</small>
                    @endif
                    @if ($draft->medicalExpense->receipt)
                        <a href="{{ route('expenses.receipt.show', $draft->medical_expense_id) }}" target="_blank" rel="noopener noreferrer">画像を開く</a>
                    @else
                        <small>画像なし</small>
                    @endif
                </div>
                <details class="receipt-draft-trash" @if (session('trash_draft_id') === $draft->id) open @endif>
                    <summary class="button button-danger-outline"><x-ui-icon name="trash" />ゴミ箱へ</summary>
                    <form method="POST" action="{{ route('drafts.destroy', $draft) }}">
                        @csrf
                        @method('DELETE')
                        <p>画像付きの下書きは画像も一緒に移動します。ゴミ箱から復元できます。</p>
                        <p><label><input type="checkbox" name="confirm[trash_draft]" value="1" required> この下書きをゴミ箱へ移す</label></p>
                        @if (in_array($draft->medicalExpense->year(), $filedYears, true))
                            <p><label><input type="checkbox" name="confirm[filed_year]" value="1" required> 申告済みの年度の記録を変更することを確認しました</label></p>
                        @endif
                        <button type="submit" class="button-danger"><x-ui-icon name="trash" />下書きをゴミ箱へ移す</button>
                    </form>
                </details>
            </li>
            @if ($loop->last)
                </ul>
            @endif
        @empty
            <p>未確認の下書きはありません。</p>
        @endforelse
        @if ($drafts->hasPages())
            <nav aria-label="下書きのページ">
                @if ($drafts->previousPageUrl()) <a class="button button-secondary" href="{{ $drafts->previousPageUrl() }}">前へ</a> @endif
                <span>{{ $drafts->currentPage() }} / {{ $drafts->lastPage() }}</span>
                @if ($drafts->nextPageUrl()) <a class="button button-secondary" href="{{ $drafts->nextPageUrl() }}">次へ</a> @endif
            </nav>
        @endif
    </section>
</x-layout>
