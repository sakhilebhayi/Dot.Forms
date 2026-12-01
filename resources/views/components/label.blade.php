@props(['value'])

<label {{ $attributes->class(['cb-label']) }}>{{ $value ?? $slot }}</label>
