{{-- The destructive action reads in stamp red, like the Reject verdict: a rule and text, never a red fill. --}}
<button {{ $attributes->class(['cb-btn', 'cb-btn--stop'])->merge(['type' => 'button']) }}>{{ $slot }}</button>
