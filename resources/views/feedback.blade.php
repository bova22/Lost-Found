@extends('layouts.app')
@section('title','Обратная связь')
@section('content')
@php
    $previous = fn ($key, $default = '') => is_string(old($key, $default)) ? old($key, $default) : '';
@endphp
<section class="form-wrap panel flow">
    <div><h1>Обратная связь</h1><p>Задайте вопрос или предложите улучшение. Обращения видит только администратор.</p></div>
    @if(session('sent'))
        <div class="success" role="status"><x-icon name="check"/> Обращение сохранено. Спасибо за помощь!</div>
        <a href="{{ route('home') }}" class="btn">К объявлениям</a>
    @else
        <form class="flow" action="{{ route('feedback.store') }}" method="post">
            @csrf
            <div class="fields">
                <label>Имя
                    <input name="name" required maxlength="120" autocomplete="name" value="{{ $previous('name', auth()->user()?->name) }}">
                    @error('name')<span class="error">{{ $message }}</span>@enderror
                </label>
                <label>Электронная почта
                    <input type="email" name="email" required maxlength="254" autocomplete="email" value="{{ $previous('email', auth()->user()?->email) }}">
                    @error('email')<span class="error">{{ $message }}</span>@enderror
                </label>
            </div>
            <label>Тема
                <select required name="topic">
                    @foreach(\App\Models\FeedbackMessage::TOPICS as $key => $topic)
                        <option value="{{ $key }}" @selected(old('topic') === $key)>{{ $topic }}</option>
                    @endforeach
                </select>
                @error('topic')<span class="error">{{ $message }}</span>@enderror
            </label>
            <label>Сообщение
                <textarea name="message" rows="6" required minlength="10" maxlength="2000" placeholder="Что произошло и как мы можем помочь?">{{ $previous('message') }}</textarea>
                @error('message')<span class="error">{{ $message }}</span>@enderror
            </label>
            <p class="hint">От 10 до 2 000 символов. Не указывайте пароли и номера документов.</p>
            <button type="submit" class="btn"><x-icon name="mail"/>Отправить обращение</button>
        </form>
    @endif
</section>
@endsection
