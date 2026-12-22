@extends('layouts.app')
@section('title','Подать объявление')
@section('content')
@php($today = now('Europe/Minsk')->toDateString())
<section class="form-wrap panel flow">
    <div><h1>Подать объявление</h1><p>Укажите приметы вещи, чтобы сервис мог подобрать совпадения.</p></div>
    <form data-api="items" action="{{ url('api/items') }}" enctype="multipart/form-data" method="post" class="flow">
        @csrf
        <fieldset class="switch">
            <legend>Что произошло?</legend>
            <label><input type="radio" name="type" value="lost" @checked(request('type') !== 'found')>Я потерял</label>
            <label><input type="radio" name="type" value="found" @checked(request('type') === 'found')>Я нашёл</label>
        </fieldset>
        <label>Что за вещь?<input name="title" maxlength="150" required placeholder="Например, синий городской рюкзак"></label>
        <div class="fields">
            <label>Категория
                <select name="category_id" required>
                    <option value="">Выберите категорию</option>
                    @foreach($categories as $category)<option value="{{ $category->id }}">{{ $category->name }}</option>@endforeach
                </select>
            </label>
            <label>Дата события<input type="date" name="event_date" required max="{{ $today }}" value="{{ $today }}"></label>
            <label>Район
                <select name="district_id">
                    <option value="">Выберите район</option>
                    @foreach($districts as $district)<option value="{{ $district->id }}">{{ $district->name }}</option>@endforeach
                </select>
            </label>
            <label>Станция метро
                <select name="metro_station_id">
                    <option value="">Выберите станцию</option>
                    @foreach($metro_stations as $station)<option value="{{ $station->id }}" @selected(request()->integer('station') === $station->id)>{{ $station->name }}</option>@endforeach
                </select>
            </label>
        </div>
        <p class="hint">Достаточно указать район или станцию метро.</p>
        <label>Где именно?<input name="location_text" maxlength="255" required placeholder="Например, у входа в парк"></label>
        <label>Описание<textarea name="description" rows="4" maxlength="5000" required placeholder="Что произошло и как выглядит вещь?"></textarea></label>
        <div class="fields">
            <label>Цвет, если известен<input name="color" maxlength="100"></label>
            <label>Бренд, если известен<input name="brand" maxlength="100"></label>
        </div>
        <label>Фотографии
            <input type="file" id="photos" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required
                data-limit="{{ \App\Services\PhotoService::MAX_PHOTOS }}" data-kb="{{ \App\Services\PhotoService::MAX_UPLOAD_KB }}">
        </label>
        <p class="hint">От 1 до 5 фото JPG, PNG или WebP до 5 МБ каждое. Первое станет обложкой. Скройте персональные данные.</p>
        <div id="preview" class="thumbs" hidden></div>
        <input type="hidden" name="contact_method" value="email">
        <p class="hint"><x-icon name="lock"/> Ваша почта доступна только вошедшим пользователям по запросу.</p>
        <p role="alert" hidden class="error"></p>
        <button type="submit" class="btn">Опубликовать</button>
    </form>
</section>
@endsection
@push('scripts')
    <script defer src="{{ asset('frontend/js/photos.js') }}"></script>
@endpush
