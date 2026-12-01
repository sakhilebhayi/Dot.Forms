{{-- EA-7: the book's filled action (ink on paper). --}}
<button {{ $attributes->class(['cb-btn', 'cb-btn--ink'])->merge(['type' => 'submit']) }}>{{ $slot }}</button>
