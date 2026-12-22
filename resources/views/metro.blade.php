@extends('layouts.app')
@section('title','Поиск по метро')
@section('content')
<div class="metro-head row spread">
    <div><h1>Поиск по метро</h1>
        <p>Выберите станцию. Цифры на схеме показывают количество открытых объявлений.</p>
    </div>
    <a class="link" href="{{ route('catalog') }}">Весь каталог <x-icon name="arrow"/></a>
</div>
@if($selected)
    <section id="metro" aria-label="Объявления по станциям Минска">
        <div class="metro-controls">
            <div class="tabs" aria-label="Тип объявления">
                @foreach(['all'=>'Все','lost'=>'Потеряно','found'=>'Найдено'] as $value=>$label)
                    <a data-map-link href="{{ route('metro', ['station'=>$selected->id, 'type'=>$value]) }}" @if($value === $type) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </div>
            <div class="legend">
                @foreach($lines as $slug=>$line)
                    <span class="rail-{{ $slug }}">{{ $line['name'] }}</span>
                @endforeach
            </div>
            <form method="get" action="{{ route('metro') }}" id="chooseStation">
                <input type="hidden" name="type" value="{{ $type }}">
                <select name="station" aria-label="Выберите станцию">
                    @foreach($stations->sortBy('name') as $option)
                        <option value="{{ $option->id }}" @selected($selected->is($option))>{{ $option->name }} ({{ $option->total }})</option>
                    @endforeach
                </select>
                <noscript><button class="btn">Открыть</button></noscript>
            </form>
        </div>
        <div class="metro-columns">
            <div class="map-panel panel">
                <div class="map-canvas" tabindex="0" aria-label="Схема метро. На небольшом экране её можно прокручивать.">
                    <svg class="railmap" viewBox="0 0 870 640" role="group" aria-label="Станции метро">
                        <g fill="none" stroke-linecap="round" stroke-width="8" aria-hidden="true">
                            @foreach($lines as $slug=>$line)
                                <path class="rail-{{ $slug }}" d="{{ $line['path'] }}" stroke="var(--rail)"/>
                            @endforeach
                        </g>
                        @foreach($lines as $slug=>$line)
                            @foreach($line['points'] as $key=>[$x,$y,$side])
                                @if($stop = $stations->get($key))
                                    <a class="stop rail-{{ $slug }}" data-map-link data-station="{{ $stop->id }}"
                                       href="{{ route('metro',['station'=>$stop->id,'type'=>$type]) }}"
                                       @if($selected->is($stop)) aria-current="location" @endif
                                       aria-label="{{ $stop->name }}, объявлений {{ $stop->total }}">
                                        <g transform="translate({{ $x }} {{ $y }})">
                                            <circle class="target" r="16"/>
                                            <circle class="dot" r="{{ $stop->total ? 11 : 7 }}"/>
                                            @if($stop->total)
                                                <text class="quantity" text-anchor="middle" y="4.6">{{ $stop->total > 99 ? '99+' : $stop->total }}</text>
                                            @endif
                                            <text class="station-label" text-anchor="{{ $side > 0 ? 'start' : 'end' }}" x="{{ $side * 21 }}" y="5.5">{{ $stop->name }}</text>
                                        </g>
                                    </a>
                                @endif
                            @endforeach
                        @endforeach
                    </svg>
                </div>
                <div class="map-note">Схема без масштаба <span>На карте объявлений <b>{{ $stations->sum('total') }}</b></span></div>
            </div>
            <aside class="panel station-info flow rail-{{ $selected->line }}" aria-live="polite">
                <div>
                    <div class="rail-label">{{ $lines[$selected->line]['name'] ?? $selected->line }} линия</div>
                    <h2>{{ $selected->name }}</h2>
                </div>
                @forelse($items as $item)
                    <a href="{{ route('items.show',$item) }}" class="station-entry">
                        <span class="mini-image"><x-cover :item="$item"/></span>
                        <div>
                            <x-badge :item="$item"/>
                            <h3>{{ $item->title }}</h3>
                            <p class="hint">{{ $item->event_date->locale('ru')->isoFormat('D MMMM YYYY') }}</p>
                        </div>
                    </a>
                @empty
                    <div class="station-empty"><x-icon name="search"/><h3>Здесь пока пусто</h3>
                        <p>{{ $type === 'all' ? 'Проверьте соседнюю станцию или добавьте своё объявление.' : 'Смените тип объявления или выберите другую станцию.' }}</p>
                    </div>
                @endforelse
                @if($selected->total)
                    <a class="btn" href="{{ route('catalog', ['metro_station_id'=>$selected->id,'type'=>$type]) }}">В каталог станции ({{ $selected->total }}) <x-icon name="arrow"/></a>
                @endif
                <a class="btn outline" href="{{ route('items.create', ['station'=>$selected->id]) }}"><x-icon name="plus"/>Добавить здесь</a>
            </aside>
        </div>
    </section>
@else
    <div class="empty panel"><h2>Список станций пока пуст</h2><a class="btn" href="{{ route('catalog') }}">Искать по району</a></div>
@endif
@endsection
@push('styles')
    <link rel="stylesheet" href="{{ asset('frontend/css/metro.css') }}">
@endpush
@push('scripts')
    <script defer src="{{ asset('frontend/js/metro.js') }}"></script>
@endpush
