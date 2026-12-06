@if ($expenses->hasPages())
    <nav aria-label="ページ送り">
        @unless ($expenses->onFirstPage())
            <a class="button button-secondary" href="{{ $expenses->previousPageUrl() }}" rel="prev">前へ</a>
        @endunless
        <span>{{ $expenses->currentPage() }} / {{ $expenses->lastPage() }} ページ（全{{ $expenses->total() }}件）</span>
        @if ($expenses->hasMorePages())
            <a class="button button-secondary" href="{{ $expenses->nextPageUrl() }}" rel="next">次へ</a>
        @endif
    </nav>
@endif
