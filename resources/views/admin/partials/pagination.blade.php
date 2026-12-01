@if ($paginator->hasPages() || $paginator->total() > 0)
<div class="pager">
    <span>{{ $paginator->firstItem() ?? 0 }}–{{ $paginator->lastItem() ?? 0 }} de {{ number_format($paginator->total(), 0, ',', '.') }}</span>
    @if ($paginator->hasPages())
    <nav aria-label="Paginación">
        @if ($paginator->onFirstPage())
            <span class="btn btn-sm is-disabled">← Anterior</span>
        @else
            <a class="btn btn-sm" href="{{ $paginator->previousPageUrl() }}" rel="prev">← Anterior</a>
        @endif
        <span class="btn btn-sm btn-ghost is-disabled num">{{ $paginator->currentPage() }} / {{ $paginator->lastPage() }}</span>
        @if ($paginator->hasMorePages())
            <a class="btn btn-sm" href="{{ $paginator->nextPageUrl() }}" rel="next">Siguiente →</a>
        @else
            <span class="btn btn-sm is-disabled">Siguiente →</span>
        @endif
    </nav>
    @endif
</div>
@endif
