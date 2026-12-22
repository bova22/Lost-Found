@extends('layouts.app')
@section('title',request()->routeIs('profile') ? 'Мои объявления' : 'Избранное')
@section('content')
<x-account-nav/>
@if(count($items))
    <x-grid :items="$items" :favorites="$favorites"/>
@else
    <div class="panel empty">
        @if(request()->routeIs('profile'))
            <h2>У вас пока нет объявлений</h2>
            <p>Расскажите о потере или находке, чтобы проверить совпадения.</p>
            <a class="btn" href="{{ route('items.create') }}">Подать объявление</a>
        @else
            <x-icon name="heart"/><h2>Здесь появятся сохранённые вещи</h2>
            <p>Нажмите на сердечко в карточке объявления.</p>
            <a class="btn" href="{{ route('catalog') }}">В каталог</a>
        @endif
    </div>
@endif
@endsection
