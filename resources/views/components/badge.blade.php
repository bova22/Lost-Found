@props(['item'])
@if($item->status === \App\Enums\ItemStatus::Published)
    <span class="badge {{ $item->type->value }}">{{ $item->type === \App\Enums\ItemType::Lost ? 'Потеряно' : 'Найдено' }}</span>
@else
    <span class="badge">{{ ['draft' => 'Черновик', 'closed' => 'Закрыто', 'hidden' => 'Скрыто'][$item->status->value] }}</span>
@endif
