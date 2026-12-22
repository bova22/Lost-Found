@props(['item'])
@php($photo = $item->photos->first())
<x-photo :item="$item" :photo="$photo" :art="\App\Support\DemoArtwork::forPhoto($item, $photo)" />
