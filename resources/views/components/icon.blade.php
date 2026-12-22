@props(['name'])
<svg {{ $attributes->class(['icon', 'i-'.$name]) }} aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round">
    <use href="{{ asset('frontend/icons.svg') }}#{{ $name }}"/>
</svg>
