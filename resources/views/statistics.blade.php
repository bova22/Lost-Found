@extends('layouts.app')
@section('title','Статистика')
@section('content')
@php($total = $rows->sum('total'))
<div class="narrow flow">
    <div><h1>Статистика объявлений</h1>
        <p>Только открытые объявления в Минске, включая учебные примеры. Данные обновляются при загрузке страницы.</p>
    </div>
    <div class="summary">
        <a href="{{ route('catalog') }}">Всего открыто<strong>{{ $total }}</strong></a>
        <a href="{{ route('catalog', ['type'=>'lost']) }}">Потеряно<strong>{{ $rows->sum('lost') }}</strong></a>
        <a href="{{ route('catalog', ['type'=>'found']) }}">Найдено<strong>{{ $rows->sum('found') }}</strong></a>
    </div>
    <div class="panel flow">
        <div class="row spread">
            <div class="tabs">
                <a href="{{ route('statistics') }}" @unless($byDistrict) aria-current="page" @endunless>По категориям</a>
                <a href="{{ route('statistics','districts') }}" @if($byDistrict) aria-current="page" @endif>По районам</a>
            </div>
            <div class="row"><span class="badge lost">Потеряно</span><span class="badge found">Найдено</span></div>
        </div>
        @forelse($rows as $data)
            <div class="stat">
                <div class="row spread">
                    @if($data['id'])
                        <a class="link" href="{{ route('catalog', [$column => $data['id']]) }}">{{ $data['name'] }}</a>
                    @else <strong>{{ $data['name'] }}</strong> @endif
                    <span>Потеряно {{ $data['lost'] }}, найдено {{ $data['found'] }}</span>
                    <b>{{ $data['total'] }}</b>
                </div>
                <div class="track" aria-hidden="true">
                    <i style="width:{{ 100*$data['lost']/$rows->first()['total'] }}%"></i>
                    <i style="width:{{ 100*$data['found']/$rows->first()['total'] }}%"></i>
                </div>
            </div>
        @empty
            <p>Пока нет открытых объявлений для сравнения.</p>
        @endforelse
        @if($total)<p class="hint">Длина полосы показывает число объявлений относительно самой большой группы. Нажмите на название, чтобы открыть подборку.</p>@endif
    </div>
</div>
@endsection
