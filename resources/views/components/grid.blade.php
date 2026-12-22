@props(['items', 'favorites'])
<div class="grid">
    @foreach ($items as $item)
        @php($cover = $item->photos->first())
        <article class="card">
            <a href="{{ route('items.show', $item) }}" class="card-link">
                <div class="media">
                    <x-photo :item="$item" :photo="$cover" :art="\App\Support\DemoArtwork::forPhoto($item, $cover)" :lazy="$loop->index >= 4"/>
                    <x-badge :item="$item"/>
                    @if(count($item->photos) > 1)
                        <span class="photo-count"><x-icon name="image" />{{ count($item->photos) }}</span>
                    @endif
                </div>
                <div class="caption">
                    <h3>{{ $item->title }}</h3>
                    <div class="meta"><x-icon name="pin" />{{ $item->district ? $item->district->name.' район' : 'м. '.$item->metroStation?->name }}</div>
                    <div class="meta"><x-icon name="calendar" /><time datetime="{{ $item->event_date->toDateString() }}">{{ $item->event_date->locale('ru')->isoFormat('D MMMM YYYY') }}</time></div>
                </div>
            </a>
            <x-heart :item="$item" :favorites="$favorites" />
        </article>
    @endforeach
</div>
<x-pages :paginator="$items"/>
