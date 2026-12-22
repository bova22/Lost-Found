@extends('layouts.app')
@section('title','Отклики')
@section('content')
@php
    $labels = ['new'=>'Новый', 'viewed'=>'Просмотрен', 'accepted'=>'Принят', 'rejected'=>'Отклонён'];
@endphp
<x-account-nav/>
<div class="narrow flow">
    <div class="row spread inbox-head">
        <nav class="tabs" aria-label="Направление откликов">
            <a href="{{ route('responses') }}" @unless($outgoing) aria-current="page" @endunless>Входящие</a>
            <a href="{{ route('responses', ['direction'=>'outgoing']) }}" @if($outgoing) aria-current="page" @endif>Отправленные</a>
        </nav>
        <form class="row" method="get" action="{{ route('responses') }}">
            @foreach($scope as $key=>$value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
            <select name="status" aria-label="Статус отклика">
                <option value="">Все статусы</option>
                @foreach($labels as $key=>$label)
                    <option value="{{ $key }}" @selected($status?->value === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn outline">Показать</button>
        </form>
    </div>
    <a class="btn" hidden id="freshReplies" href="{{ route('responses',['status'=>'new']) }}">Показать новые отклики</a>
    @if(isset($scope['item']))
        <div class="row spread">
            <h2>{{ $filter ? 'Отклики на «'.$filter->title.'»' : 'История откликов' }}</h2>
            <a class="link" href="{{ route('responses',['direction'=>$scope['direction']]) }}">Все объявления</a>
        </div>
    @endif
    @forelse($responses as $entry)
        @php
            $item = $entry->item && Gate::allows('view', $entry->item) ? $entry->item : null;
            $open = $item?->status === \App\Enums\ItemStatus::Published;
            $state = $entry->status->value;
        @endphp
        <article class="panel letter flow" id="reply-{{ $entry->id }}">
            <div class="letter-head">
                @if($item)
                    <a class="mini-image" href="{{ route('items.show',$item) }}"><x-cover :item="$item"/></a>
                @else
                    <span class="unavailable"><x-icon name="lock"/></span>
                @endif
                <div>
                    <h3>
                        @if($item)<a href="{{ route('items.show',$item) }}">{{ $item->title }}</a>
                        @else Объявление недоступно @endif
                    </h3>
                    <p class="hint">{{ $outgoing ? 'Вы' : $entry->responder->name }} · {{ $entry->created_at->timezone('Europe/Minsk')->locale('ru')->isoFormat('D MMMM YYYY, HH:mm') }}</p>
                </div>
                <span class="badge state-{{ $state }}">{{ $labels[$state] }}</span>
            </div>
            <p class="preserve letter-text">{{ $entry->message }}</p>
            @if(!$open)
                <p class="hint">Объявление больше не участвует в поиске. История отклика сохранена.</p>
            @elseif($outgoing)
                @if($state === 'accepted')
                    <p>Автор принял отклик. Откройте объявление, чтобы связаться и договориться о встрече.</p>
                @endif
                <a class="link" href="{{ route('items.show',$item) }}">{{ $state === 'rejected' ? 'Откликнуться ещё раз' : 'Перейти к объявлению' }} <x-icon name="arrow"/></a>
            @elseif(in_array($state, ['new','viewed']))
                <form method="post" class="flow tight" action="{{ url('/api/responses/'.$entry->id) }}"
                      data-api="responses/{{ $entry->id }}" data-next="{{ route('responses', $scope + ['page'=>$responses->currentPage()]) }}">
                    @csrf
                    @method('PATCH')
                    <p class="hint">Примите отклик, если приметы совпали. Объявление останется открытым до передачи вещи.</p>
                    <p role="alert" class="error" hidden></p>
                    <div class="row">
                        <button class="btn" type="submit" name="status" value="accepted" data-confirm="Принять отклик? Автор отклика увидит решение. Изменить его будет нельзя."><x-icon name="check"/>Принять</button>
                        @if($state === 'new')<button class="btn outline" type="submit" name="status" value="viewed">Отметить прочитанным</button>@endif
                        <button class="danger" type="submit" name="status" value="rejected" data-confirm="Отклонить отклик? Пользователь сможет написать ещё раз.">Отклонить</button>
                    </div>
                </form>
            @elseif($state === 'accepted')
                <form class="flow tight" method="post" action="{{ url('/api/items/'.$item->id.'/close') }}"
                      data-api="items/{{ $item->id }}/close" data-next="{{ route('items.show',$item) }}"
                      data-confirm="Вещь уже передана владельцу? Объявление будет закрыто без возможности повторной публикации.">
                    @csrf
                    <input type="hidden" name="resolution" value="returned">
                    <p>Дождитесь передачи вещи и только после этого подтвердите возврат.</p>
                    <p role="alert" hidden class="error"></p>
                    <div class="row">
                        <button class="btn" type="submit"><x-icon name="check"/>Вещь возвращена</button>
                        <a class="link" href="{{ route('safety') }}">Безопасная встреча</a>
                    </div>
                </form>
            @endif
        </article>
    @empty
        <div class="panel empty">
            <x-icon name="message"/>
            <h2>{{ $status || $filter ? 'Нет откликов по этому фильтру' : ($outgoing ? 'Вы ещё не отправляли отклики' : 'Новых сообщений пока нет') }}</h2>
            @if($status || $filter)
                <a class="btn outline" href="{{ route('responses',['direction'=>$scope['direction']]) }}">Сбросить фильтры</a>
            @elseif($outgoing)
                <p>Узнали свою вещь или нашли чужую? Откройте объявление и напишите автору.</p>
                <a class="btn" href="{{ route('catalog') }}">Открыть каталог</a>
            @else
                <p>Здесь появятся ответы на ваши объявления.</p>
                <a class="btn" href="{{ route('profile') }}">Мои объявления</a>
            @endif
        </div>
    @endforelse
    <x-pages :paginator="$responses"/>
</div>
@endsection
