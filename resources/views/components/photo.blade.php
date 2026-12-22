@props(['item', 'photo', 'art' => null, 'lazy' => true])
@if($art)
    <span class="art art-{{ $art }}" role="img" aria-label="Иллюстрация к объявлению «{{ $item->title }}»">
        <svg viewBox="0 0 280 190" aria-hidden="true"><use href="{{ asset('frontend/things.svg') }}#{{ $art }}"/></svg>
    </span>
@elseif($photo)
    <img src="{{ url('api/photos/'.$photo->id) }}" alt="{{ $item->title }}" @if($lazy) loading="lazy" @endif>
@else
    <span class="no-photo"><x-icon name="image" />Без фото</span>
@endif
