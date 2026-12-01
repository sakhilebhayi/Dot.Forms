@props(['for'])

@error($for)
    <p {{ $attributes->class(['cb-error']) }} role="alert">{{ $message }}</p>
@enderror
