<div class="cb-leaf__head">
    <h2 class="cb-leaf__title">{{ $title }}</h2>

    @if (filled($description ?? null))
        <p class="cb-leaf__desc">{{ $description }}</p>
    @endif

    {{ $aside ?? '' }}
</div>
