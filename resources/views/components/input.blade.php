@props(['disabled' => false])

<input {{ $disabled ? 'disabled' : '' }} {!! $attributes->class(['cb-input']) !!}>
