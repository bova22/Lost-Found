<div class="row spread account">
    <div><h1>{{ auth()->user()->name }}</h1><p>{{ auth()->user()->email }}</p></div>
    <form method="post" data-api="auth/logout">
        <p role="alert" hidden class="error"></p>
        <button class="btn outline" type="submit">Выйти</button>
    </form>
</div>
<nav class="row subnav" aria-label="Личный кабинет">
    @foreach(['profile'=>'Мои объявления','favorites'=>'Избранное','matches'=>'Совпадения','responses'=>'Отклики'] as $name=>$label)
        <a href="{{ route($name) }}" @if(request()->routeIs($name)) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
    @if(auth()->user()->isAdmin())<a href="{{ route('feedback.inbox') }}">Обращения</a>@endif
</nav>
