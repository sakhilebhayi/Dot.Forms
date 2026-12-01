@props(['submit'])

{{-- A leaf of the book: what it is on the left, the sheet to fill in on the right. --}}
<section {{ $attributes->class(['cb-leaf']) }}>
    <x-section-title>
        <x-slot name="title">{{ $title }}</x-slot>
        <x-slot name="description">{{ $description }}</x-slot>
    </x-section-title>

    <form class="cb-leaf__sheet" wire:submit="{{ $submit }}">
        <div class="cb-leaf__fill">
            {{ $form }}
        </div>

        @if (isset($actions))
            <div class="cb-leaf__foot">
                {{ $actions }}
            </div>
        @endif
    </form>
</section>
