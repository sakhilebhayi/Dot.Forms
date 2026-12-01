<section {{ $attributes->class(['cb-leaf']) }}>
    <x-section-title>
        <x-slot name="title">{{ $title }}</x-slot>
        <x-slot name="description">{{ $description }}</x-slot>
    </x-section-title>

    <div class="cb-leaf__sheet">
        <div class="cb-leaf__fill">
            {{ $content }}
        </div>
    </div>
</section>
