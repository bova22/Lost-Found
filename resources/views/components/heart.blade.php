@props(['item', 'favorites'])
@if($item->status === \App\Enums\ItemStatus::Published)
    @php($on = in_array($item->id, $favorites))
    @auth
        <button type="button" class="save icon-btn" data-save="{{ $item->id }}" aria-pressed="{{ $on ? 'true' : 'false' }}"
                aria-label="{{ $on ? 'Убрать из избранного' : 'В избранное' }}" title="{{ $on ? 'Убрать из избранного' : 'В избранное' }}">
            <x-icon name="heart" />
        </button>
    @else
        <a href="{{ route('login', ['next' => 'item', 'id' => $item->id]) }}" class="save icon-btn" aria-label="Войдите, чтобы сохранить объявление" title="Войдите, чтобы сохранить"><x-icon name="heart" /></a>
    @endauth
@endif
