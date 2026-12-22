@extends('layouts.app')
@section('title','Страница не найдена')
@section('content')
<div class="panel empty"><h1>Страница недоступна</h1><p>Проверьте ссылку. Возможно, объявление уже закрыто.</p>
<a class="btn" href="{{ route('home') }}">К объявлениям</a></div>
@endsection
