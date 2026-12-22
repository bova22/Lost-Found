@props(['paginator'])
@if($paginator->hasPages())
    <nav class="pages" aria-label="Страницы">
        @if($paginator->previousPageUrl()) <a rel="prev" href="{{ $paginator->previousPageUrl() }}" aria-label="Предыдущая страница"><x-icon name="back"/></a> @endif
        @php($last = $paginator->lastPage())
        @php($current = $paginator->currentPage())
        @php($numbers = collect([1, $current-1, $current, $current+1, $last])->filter(fn($n) => $n > 0 && $n <= $last)->unique()->sort()->values())
        @foreach($numbers as $i => $number)
            @if($i && $number - $numbers[$i-1] > 1) <span>…</span> @endif
            <a href="{{ $paginator->url($number) }}" @if($number === $current) aria-current="page" @endif>{{ $number }}</a>
        @endforeach
        @if($paginator->nextPageUrl()) <a rel="next" href="{{ $paginator->nextPageUrl() }}" aria-label="Следующая страница"><x-icon name="next"/></a> @endif
    </nav>
@endif
