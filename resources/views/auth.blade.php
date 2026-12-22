@extends('layouts.app')
@php
    $title = ['login'=>'Вход','register'=>'Регистрация','forgot'=>'Восстановление пароля','reset'=>'Новый пароль'][$mode];
    $action = ['login'=>'login','register'=>'register','forgot'=>'forgot-password','reset'=>'reset-password'][$mode];
    $new = in_array($mode, ['register','reset']);
    $next = request('next') === 'item' && request()->integer('id') > 0 ? ['next'=>'item','id'=>request()->integer('id')] : [];
    $target = $next ? route('items.show',$next['id']) : route('account.start');
@endphp
@section('title',$title)
@section('content')
<section class="form-wrap compact panel flow">
    <h1>{{ $title }}</h1>
    @if(in_array($mode,['login','register']))
        <div class="tabs">
            <a href="{{ route('login',$next) }}" @if($mode === 'login') aria-current="page" @endif>Вход</a>
            <a href="{{ route('register',$next) }}" @if($mode === 'register') aria-current="page" @endif>Регистрация</a>
        </div>
    @endif
    <form method="post" class="flow" action="{{ url('/api/auth/'.$action) }}" data-api="auth/{{ $action }}" data-next="{{ $mode === 'reset' ? route('login') : $target }}">
        @csrf
        @if($mode === 'register')
            <label>Имя<input name="name" required autocomplete="name" maxlength="120"></label>
        @endif
        @if($mode === 'reset')
            <input type="hidden" name="token" value="{{ request()->route('token') ?? request()->string('token') }}">
        @endif
        <label>Электронная почта
            <input type="email" name="email" required autocomplete="email" maxlength="254" value="{{ $mode === 'reset' ? request()->string('email') : '' }}">
        </label>
        @unless($mode === 'forgot')
            <label>Пароль
                <input type="password" name="password" required autocomplete="{{ $new ? 'new-password' : 'current-password' }}" @if($new) minlength="8" @endif>
            </label>
        @endunless
        @if($new)
            <label>Повторите пароль<input type="password" name="password_confirmation" required minlength="8" autocomplete="new-password"></label>
            <p class="hint">Используйте не меньше 8 символов.</p>
        @endif
        <p role="alert" class="error" hidden></p>
        <button type="submit" class="btn">{{ ['login'=>'Войти','register'=>'Создать аккаунт','forgot'=>'Отправить ссылку','reset'=>'Сохранить пароль'][$mode] }}</button>
        @if($mode === 'login')<a class="link" href="{{ route('password.request') }}">Забыли пароль?</a>@endif
    </form>
    @if($mode === 'forgot')
        <p role="status" id="sent" hidden>Если адрес зарегистрирован, проверьте почту. Для смены пароля перейдите по ссылке из письма.</p>
        <a class="link" href="{{ route('login') }}">Вернуться ко входу</a>
    @endif
</section>
@endsection
