@extends('layouts.app')
@section('title', 'Бюро находок Минска')
@section('content')
@php
    $home = request()->routeIs('home');
    $type = $filters['type'] ?? 'all';
    $query = \Illuminate\Support\Arr::except($filters, ['page']);
    $active = count(\Illuminate\Support\Arr::only($query, ['category_id','district_id','metro_station_id','date_from','date_to']));
@endphp
<form method="get" action="{{ route('catalog') }}" id="search">
    @if(!$home)<h1>Поиск объявлений</h1>@endif
    <section class="{{ $home ? 'hero' : 'mini-search' }}">
        @if($home)
            <img class="scene" src="{{ asset('frontend/minsk.svg') }}" alt="">
            <h1>Бюро находок Минска</h1>
            <p>Найдите потерянную вещь или помогите вернуть её владельцу.</p>
        @endif
        <div class="searchbar">
            <x-icon name="search" />
            <input type="search" name="q" maxlength="200" value="{{ $filters['q'] ?? '' }}" aria-label="Что вы ищете?" placeholder="Что вы ищете?">
            <button class="btn">Найти</button>
        </div>
        @if($home)
            <div class="quick">
                <a class="by-metro" href="{{ route('metro') }}"><x-icon name="metro" />По метро</a>
                @foreach (['keys' => 'Ключи', 'documents' => 'Документы', 'electronics' => 'Электроника', 'animals' => 'Животные'] as $slug => $label)
                    @if($category = $categories->firstWhere('slug', $slug))
                        <a href="{{ route('catalog', ['category_id' => $category->id]) }}"><x-icon :name="$slug" />{{ $label }}</a>
                    @endif
                @endforeach
            </div>
        @endif
    </section>
    <div class="toolbar">
        <div class="section-title"><h2>{{ $home ? 'Свежие объявления' : 'Результаты' }}</h2><span class="total">{{ $items->total() }}</span></div>
        <div class="tabs" aria-label="Тип объявления">
            @foreach(['all' => 'Все', 'lost' => 'Потеряно', 'found' => 'Найдено'] as $value => $label)
                <a href="{{ route('catalog', array_replace($query, ['type' => $value])) }}" @if($type === $value) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </div>
        <input type="hidden" name="type" value="{{ $type }}">
        <div class="tools">
            <button class="btn outline" type="button" aria-controls="filters" aria-expanded="{{ $active || $errors->any() ? 'true' : 'false' }}" id="toggleFilters">
                <x-icon name="filters" />Фильтры {{ $active ?: '' }}
            </button>
            <label class="sort"><x-icon name="sort" />
                <select name="sort" aria-label="Сортировка" id="sort">
                    @foreach(['newest' => 'Сначала новые', 'oldest' => 'Сначала старые', 'relevance' => 'По совпадению'] as $key => $sort)
                        <option value="{{ $key }}" @selected(($filters['sort'] ?? 'newest') === $key)>{{ $sort }}</option>
                    @endforeach
                </select>
            </label>
        </div>
    </div>
    <div id="filters" class="panel filter-fields" @if(!$active && !$errors->any()) hidden @endif>
        @foreach(['category_id' => ['Категория', $categories], 'district_id' => ['Район', $districts], 'metro_station_id' => ['Метро', $metro_stations]] as $name => [$label, $options])
            <label>{{ $label }}
                <select name="{{ $name }}">
                    <option value="">Все</option>
                    @foreach($options as $option)
                        <option value="{{ $option->id }}" @selected(($filters[$name] ?? null) == $option->id)>{{ $option->name }}</option>
                    @endforeach
                </select>
            </label>
        @endforeach
        <label>Дата с<input type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}"></label>
        <label>Дата по<input type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}"></label>
        <div class="row"><button class="btn">Применить</button><a class="link" href="{{ route('catalog') }}">Сбросить</a></div>
    </div>
    @if($errors->any())<p role="alert" class="error">{{ $errors->first() }}</p>@endif
</form>
@if($items->count())
    <x-grid :items="$items" :favorites="$favorites" />
@else
    <div class="panel empty">
        <x-icon name="search"/>
        <h2>{{ $home ? 'Объявлений пока нет' : 'Ничего не найдено' }}</h2>
        @unless($home)<p>Проверьте запрос или расширьте область поиска.</p><a class="btn outline" href="{{ route('catalog') }}">Сбросить фильтры</a>@endunless
        <a class="btn" href="{{ route('items.create') }}">Подать объявление</a>
    </div>
@endif
@endsection
