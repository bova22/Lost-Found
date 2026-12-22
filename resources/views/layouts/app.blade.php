<!doctype html>
<html lang="ru" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Потери и находки в Минске. Ищите по району, станции метро и дате, публикуйте объявления и проверяйте совпадения.">
    <meta name="referrer" content="strict-origin">
    <title>@yield('title') — Lost&amp;Found</title>
    <link rel="icon" href="{{ asset('frontend/mark.svg') }}">
    <script src="{{ asset('frontend/js/config.js') }}"></script>
    <link rel="stylesheet" href="{{ asset('frontend/css/styles.css') }}">
    <link rel="stylesheet" href="{{ asset('frontend/css/community.css') }}">
    @stack('styles')
</head>
<body>
<a class="skip" href="#main">К содержанию</a>
<header class="header">
    <div class="wrap bar">
        <a href="{{ route('home') }}" class="logo" aria-label="Lost&Found, на главную">
            <img src="{{ asset('frontend/mark.svg') }}" width="38" height="38" alt="">
            <span>Lost<b>&amp;</b>Found</span>
        </a>
        <nav class="links" aria-label="Разделы сайта" id="sections">
            @foreach (['home' => 'Объявления', 'metro' => 'Метро', 'statistics' => 'Статистика', 'about' => 'О сервисе', 'feedback' => 'Обратная связь'] as $name => $label)
                <a href="{{ route($name) }}" @if(request()->routeIs($name) || ($name === 'home' && request()->routeIs('catalog','items.show'))) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        <div class="actions">
            <button type="button" class="icon-btn" id="theme" title="Переключить тему" aria-label="Переключить тему">
                <x-icon name="moon" /><x-icon name="sun" />
            </button>
            <a class="icon-btn" href="{{ route('favorites') }}" aria-label="Избранное" title="Избранное"><x-icon name="heart" /></a>
            @auth
                <a class="icon-btn inbox-link" data-check="{{ route('responses.unread') }}" data-count="{{ $unread }}" href="{{ route('responses') }}" aria-label="Отклики, новых {{ $unread }}" title="Отклики">
                    <x-icon name="message"/>
                    <span @if(!$unread) hidden @endif>{{ $unread > 99 ? '99+' : $unread }}</span>
                </a>
            @endauth
            <a class="user-link" href="{{ auth()->check() ? route('profile') : route('login') }}">
                <x-icon name="person" /><span>{{ auth()->check() ? 'Кабинет' : 'Войти' }}</span>
            </a>
            <a href="{{ route('items.create') }}" class="btn publish" aria-label="Подать объявление"><x-icon name="plus" /><span>Подать объявление</span></a>
            <button type="button" class="icon-btn menu" aria-controls="sections" aria-expanded="false" aria-label="Меню"><x-icon name="menu" /></button>
        </div>
    </div>
</header>
<main id="main" class="wrap">
    @yield('content')
</main>
<footer>
    <div class="wrap foot">
        <span>Lost&amp;Found · Минск @if(config('database.default') === 'sqlite' && app()->environment('local')) · Учебная база @endif</span>
        <a href="{{ route('about') }}">О сервисе</a>
        <a href="{{ route('safety') }}">Безопасность</a>
        <a href="{{ route('feedback') }}">Обратная связь</a>
        @if(auth()->user()?->isAdmin()) <a href="{{ route('feedback.inbox') }}">Обращения</a> @endif
    </div>
</footer>
<div id="toast" role="status" hidden></div>
<script src="{{ asset('frontend/js/api.js') }}" defer></script>
<script src="{{ asset('frontend/js/app.js') }}" defer></script>
@auth<script src="{{ asset('frontend/js/inbox.js') }}" defer></script>@endauth
@stack('scripts')
</body>
</html>
