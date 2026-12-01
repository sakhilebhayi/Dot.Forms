@props(['name' => '', 'large' => false])

{{-- Initials in a paper tag. Replaces Jetstream's remote avatar (a request to a third party with the person's name in it). --}}
@php($initials = \Illuminate\Support\Str::of((string) $name)->trim()->explode(' ')->filter()->map(fn ($part) => \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($part, 0, 1)))->take(2)->implode(''))
<span {{ $attributes->class(['cb-tag', 'cb-tag--lg' => $large]) }} aria-hidden="true">{{ $initials !== '' ? $initials : '·' }}</span>
