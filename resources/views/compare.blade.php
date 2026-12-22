@extends('layouts.app')
@section('title','Сравнение объявлений')
@section('content')
@php
    $pair = [$item, $candidate];
    $attributes = [
        'Категория' => fn ($i) => $i->category?->name,
        'Дата события' => fn ($i) => $i->event_date->locale('ru')->isoFormat('D MMMM YYYY'),
        'Метро' => fn ($i) => $i->metroStation?->name,
        'Район' => fn ($i) => $i->district?->name,
        'Место' => fn ($i) => $i->location_text,
        'Цвет' => fn ($i) => $i->color,
        'Бренд' => fn ($i) => $i->brand,
        'Приметы' => fn ($i) => $i->distinctive_features,
    ];
@endphp
<a class="back" href="{{ route('matches', $item) }}"><x-icon name="back"/>К совпадениям</a>
<h1 class="comparison-title">Сравнение объявлений</h1>
<div class="compare-grid">
    <article class="compare-sheet panel">
        <div class="compare-pair">
            @foreach($pair as $target)
                <section>
                    <div class="media">
                        <x-cover :item="$target"/>
                        <x-badge :item="$target"/>
                        @if($loop->last)<x-heart :item="$target" :favorites="$favorites"/>@endif
                    </div>
                    <p class="hint">{{ $loop->first ? 'Ваше объявление' : 'Похожее объявление' }}</p>
                    <h2><a href="{{ route('items.show',$target) }}">{{ $target->title }}</a></h2>
                </section>
            @endforeach
        </div>
        <dl class="compare-data">
            @foreach($attributes as $label=>$value)
                @php
                    $left = $value($item);
                    $right = $value($candidate);
                    $same = filled($left) && $left === $right;
                @endphp
                @if(filled($left) || filled($right))
                    <div @class(['attribute', 'equal'=>$same])>
                        <dt>{{ $label }} @if($same)<x-icon name="check"/> Совпадает @endif</dt>
                        <dd class="attribute-values"><div>{{ $left ?: '—' }}</div><div>{{ $right ?: '—' }}</div></dd>
                    </div>
                @endif
            @endforeach
        </dl>
        <details class="attribute">
            <summary>Описания целиком</summary>
            <div class="attribute-values">
                @foreach($pair as $target)<p class="preserve">{{ $target->description }}</p>@endforeach
            </div>
        </details>
    </article>
    <aside class="panel verdict flow">
        <div class="judgement">
            <div class="ring" style="--points:{{ (float)$match->score }}">
                <div><b>{{ (float)$match->score }}</b>из 100</div>
            </div>
            <div>
                <h2>Сходство</h2>
                <p class="hint">Оценка помогает выбрать, что проверить в первую очередь.</p>
            </div>
        </div>
        <div class="factors">
            @foreach($match->reasons_json as $reason)
                @php($max = $weights[$reason['feature']] ?? 100)
                <div>
                    <div class="factor-label"><span>{{ $reason['label'] }}</span><b>+{{ $reason['points'] }} / {{ $max }}</b></div>
                    <div class="factor-line" aria-hidden="true"><i style="width:{{ min(100, 100 * $reason['points'] / max(1,$max)) }}%"></i></div>
                </div>
            @endforeach
        </div>
        <p class="hint">Уточните особую примету, которой нет на фото. Баллы не подтверждают право на вещь.</p>
        <a class="btn" href="{{ route('items.show',$candidate) }}">Открыть объявление <x-icon name="arrow"/></a>
        <form class="discard" method="post" action="{{ url('/api/items/'.$item->id.'/matches/'.$match->id) }}"
              data-api="items/{{ $item->id }}/matches/{{ $match->id }}" data-method="DELETE"
              data-next="{{ route('matches',$item) }}" data-confirm="Скрыть эту пару из ваших совпадений? Сами объявления останутся доступны.">
            @csrf
            @method('DELETE')
            <p class="error" role="alert" hidden></p>
            <button type="submit" class="link">Не подходит, скрыть пару</button>
        </form>
    </aside>
</div>
@endsection
