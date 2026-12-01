@if ($errors->any())
    <div {{ $attributes->class(['cb-note', 'cb-note--bad']) }} role="alert">
        <p class="cb-note__head">{{ __('Something needs another look.') }}</p>

        <ul class="cb-note__list">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
