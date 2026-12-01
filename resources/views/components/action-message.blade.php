@props(['on'])

{{-- A polite status slip: announced to a screen reader when it appears, gone after two seconds. --}}
<div x-data="{ shown: false, timeout: null }"
    x-init="@this.on('{{ $on }}', () => { clearTimeout(timeout); shown = true; timeout = setTimeout(() => { shown = false }, 2000); })"
    x-show.transition.out.opacity.duration.1500ms="shown"
    x-cloak
    role="status"
    {{ $attributes->class(['cb-saved']) }}>
    {{ $slot->isEmpty() ? 'Saved.' : $slot }}
</div>
