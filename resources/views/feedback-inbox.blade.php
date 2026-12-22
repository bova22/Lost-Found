@extends('layouts.app')
@section('title','Обращения')
@section('content')
<div class="narrow flow">
    <div><a class="back" href="{{ route('profile') }}"><x-icon name="back"/>Кабинет</a>
    <h1>Обращения пользователей</h1></div>
    @forelse($messages as $entry)
        <article class="panel flow">
            <div class="row spread">
                <h2>{{ \App\Models\FeedbackMessage::TOPICS[$entry->topic] }}</h2>
                <time>{{ $entry->created_at->timezone('Europe/Minsk')->format('d.m.Y H:i') }}</time>
            </div>
            <p class="preserve">{{ $entry->message }}</p>
            <p>{{ $entry->name }} · {{ $entry->email }}</p>
        </article>
    @empty
        <p class="panel">Обращений пока нет.</p>
    @endforelse
    <x-pages :paginator="$messages"/>
</div>
@endsection
