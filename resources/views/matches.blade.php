@extends('layouts.app')
@section('title','Совпадения')
@section('content')
<x-account-nav/>
<div class="narrow flow">
    @if($item)
        <div class="row spread"><h2>Совпадения для «{{ $item->title }}»</h2><a class="link" href="{{ route('matches') }}">Все совпадения</a></div>
    @endif
    @if(count($matches))<p>Чем больше совпало признаков, тем выше оценка. Перед передачей проверьте деталь, которую знает только владелец.</p>@endif
    @forelse($matches as $pair)
        @php($other = $pair->candidateItem)
        @php($photo = $other->photos->first())
        <article class="panel match">
            <a class="media" href="{{ route('items.show',$other) }}">
                <x-photo :item="$other" :photo="$photo" :art="\App\Support\DemoArtwork::forPhoto($other,$photo)"/>
                <x-badge :item="$other"/>
            </a>
            <div class="flow tight">
                @unless($item)
                <p class="hint">Ваше объявление «<a class="link" href="{{ route('items.show',$pair->sourceItem) }}">{{ $pair->sourceItem->title }}</a>»</p>
                @endunless
                <h2><a href="{{ route('items.show',$other) }}">{{ $other->title }}</a></h2>
                <p>{{ $other->location_text }} · {{ $other->event_date->format('d.m.Y') }}</p>
                <div class="row">
                    <strong class="score">{{ (float)$pair->score }} из 100</strong>
                    <a class="btn" href="{{ route('compare',[$pair->sourceItem,$pair]) }}"><x-icon name="compare"/>Сравнить</a>
                    <a class="link" href="{{ route('items.show',$other) }}">Открыть объявление <x-icon name="arrow"/></a>
                </div>
                <details>
                    <summary>Почему совпало?</summary>
                    <dl>
                        @foreach($pair->reasons_json as $reason)
                            <div><dt>{{ $reason['label'] }}</dt><dd>+{{ $reason['points'] }}</dd></div>
                        @endforeach
                    </dl>
                </details>
            </div>
        </article>
    @empty
        <div class="panel empty">
            <h2>Пока нет подходящих совпадений</h2>
            <p>Когда появится похожее объявление, вы увидите его здесь.</p>
            <a class="btn outline" href="{{ route('catalog') }}">Искать в каталоге</a>
        </div>
    @endforelse
    <x-pages :paginator="$matches"/>
</div>
@endsection
