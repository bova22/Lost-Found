@extends('layouts.app')
@section('title', $item->title)
@section('content')
<a class="back" href="{{ route('catalog') }}"><x-icon name="back"/>К объявлениям</a>
<article class="duo">
    <div class="gallery">
        @php($cover = $item->photos->first())
        @php($art = \App\Support\DemoArtwork::forPhoto($item, $cover))
        <div class="stage">
            <button type="button" id="zoom" aria-label="Увеличить изображение" @disabled(!$cover)><x-photo :item="$item" :photo="$cover" :art="$art" :lazy="false"/></button>
            <x-heart :item="$item" :favorites="$favorites"/>
        </div>
        @if($art || count($item->photos)>1)
            <div class="thumbs" role="group" aria-label="Галерея">
                @if($art)
                    <button class="thumb" aria-label="Иллюстрация" aria-pressed="true"><x-photo :item="$item" :photo="$cover" :art="$art"/></button>
                @endif
                @foreach($item->photos as $photo)
                    <button class="thumb" aria-label="Фото {{ $loop->iteration }}" aria-pressed="{{ !$art && $loop->first ? 'true' : 'false' }}"><x-photo :item="$item" :photo="$photo"/></button>
                @endforeach
            </div>
            @if($art)<p class="hint">Учебный пример. После иллюстрации показаны исходные изображения.</p>@endif
        @endif
        <dialog id="lightbox" aria-label="Просмотр фотографии">
            <button type="button" class="icon-btn" id="exitPhoto" aria-label="Закрыть"><x-icon name="close"/></button>
            <div id="large"></div>
            <div class="row" id="galleryNav">
                <button type="button" class="icon-btn" data-shift="-1" aria-label="Предыдущее фото"><x-icon name="back"/></button>
                <span id="counter" aria-live="polite"></span>
                <button type="button" class="icon-btn" data-shift="1" aria-label="Следующее фото"><x-icon name="next"/></button>
            </div>
        </dialog>
    </div>
    <div class="panel flow">
        <div class="row spread"><x-badge :item="$item"/><button class="link" id="share"><x-icon name="copy"/> Скопировать ссылку</button></div>
        <h1>{{ $item->title }}</h1>
        <div class="flow tight">
            <div class="meta"><x-icon name="calendar"/>{{ $item->event_date->locale('ru')->isoFormat('D MMMM YYYY') }}</div>
            <div class="meta"><x-icon name="pin"/>{{ $item->location_text }}</div>
        </div>
        <p class="preserve">{{ $item->description }}</p>
        <dl>
            @foreach(['Категория'=>$item->category?->name, 'Район'=>$item->district?->name, 'Метро'=>$item->metroStation?->name, 'Цвет'=>$item->color, 'Бренд'=>$item->brand, 'Приметы'=>$item->distinctive_features] as $label=>$value)
                @if(filled($value))<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endif
            @endforeach
        </dl>
        @guest
            <a class="btn" href="{{ route('login', ['next'=>'item','id'=>$item->id]) }}">Войти для связи с автором</a>
        @endguest
        @can('revealContact', $item)
            @if($activeResponse)
                <a class="btn" href="{{ route('responses', ['direction'=>'outgoing', 'item'=>$item->id]) }}">
                    <x-icon name="message"/>Мой отклик
                </a>
            @else
                <details id="respond" class="reply-box">
                    <summary class="btn"><x-icon name="message"/>Откликнуться</summary>
                    <form class="flow" action="{{ url('/api/items/'.$item->id.'/responses') }}" method="post" data-api="items/{{ $item->id }}/responses" data-next="{{ route('responses',['direction'=>'outgoing','item'=>$item->id]) }}">
                        @csrf
                        <label>Сообщение автору
                            <textarea name="message" rows="4" required maxlength="1000" placeholder="Напишите, где вы видели вещь или по какой примете её узнали"></textarea>
                        </label>
                        <p class="hint">Отклик видите только вы и автор объявления. Не указывайте пароли, коды и номера документов.</p>
                        <p role="alert" hidden class="error"></p>
                        <button class="btn" type="submit">Отправить отклик</button>
                    </form>
                </details>
            @endif
            <button class="btn outline" data-contact="{{ $item->id }}">Показать контакт</button>
            <p class="success" id="contact" aria-live="polite" hidden></p>
        @endcan
        @can('viewMatches', $item)
            @if($item->status === \App\Enums\ItemStatus::Published)
                <a class="btn" href="{{ route('matches', $item) }}">Проверить совпадения</a>
            @elseif($item->resolution === \App\Enums\ItemResolution::Returned)
                <div class="success" role="status"><x-icon name="check"/> Вещь возвращена владельцу. Объявление снято с публикации.</div>
            @endif
            @if($item->responses_count)
                <a class="btn outline" href="{{ route('responses',['item'=>$item->id]) }}"><x-icon name="message"/>Отклики ({{ $item->responses_count }})</a>
            @endif
            @can('close', $item)
                <details>
                    <summary>Закрыть объявление</summary>
                    <form class="flow" method="post" action="{{ url('api/items/'.$item->id.'/close') }}" data-api="items/{{ $item->id }}/close" data-next="{{ route('profile') }}" data-confirm="Закрыть объявление? Повторно открыть его будет нельзя.">
                        <label>Чем закончился поиск?
                            <select name="resolution">
                                <option value="returned">Вещь возвращена</option><option value="owner_found">Владелец найден</option>
                                <option value="not_found">Не удалось найти</option><option value="other">Другое</option>
                            </select>
                        </label>
                        <p role="alert" hidden class="error"></p><button class="btn outline" type="submit">Подтвердить закрытие</button>
                    </form>
                </details>
            @endcan
            <form method="post" data-api="items/{{ $item->id }}" data-method="DELETE" data-next="{{ route('profile') }}" data-confirm="Удалить объявление из каталога и кабинета?">
                <p role="alert" hidden class="error"></p><button type="submit" class="danger">Удалить объявление</button>
            </form>
        @endcan
        <a class="link" href="{{ route('safety') }}">Как безопасно передать вещь</a>
    </div>
</article>
@endsection
@push('scripts')
    <script defer src="{{ asset('frontend/js/photos.js') }}"></script>
@endpush
