@props(['id', 'maxWidth', 'labelledby' => null])

@php
$id = $id ?? md5($attributes->wire('model'));

$maxWidth = ['sm' => 'sm', 'md' => 'md', 'lg' => 'lg', 'xl' => 'xl', '2xl' => '2xl'][$maxWidth ?? '2xl'] ?? '2xl';
@endphp

{{-- A dialog: named by its title, focus trapped while open, Escape and the veil close it. Opacity only. --}}
<div
    x-data="{ show: @entangle($attributes->wire('model')) }"
    x-on:close.stop="show = false"
    x-on:keydown.escape.window="show = false"
    x-show="show"
    x-cloak
    id="{{ $id }}"
    class="jetstream-modal cb-modal"
    role="dialog"
    aria-modal="true"
    @if ($labelledby) aria-labelledby="{{ $labelledby }}" @endif
>
    <div x-show="show" class="cb-modal__veil" x-on:click="show = false" aria-hidden="true"
         x-transition:enter="transition-opacity duration-150" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
         x-transition:leave="transition-opacity duration-100" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"></div>

    <div x-show="show" class="cb-modal__sheet cb-modal__sheet--{{ $maxWidth }}"
         x-trap.inert.noscroll="show"
         x-transition:enter="transition-opacity duration-150" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
         x-transition:leave="transition-opacity duration-100" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0">
        {{ $slot }}
    </div>
</div>
