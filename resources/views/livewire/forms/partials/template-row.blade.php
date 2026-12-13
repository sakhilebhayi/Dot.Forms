{{-- One built-in template in the list (T5): name, what it is for, its place and notice, how many fields, then Preview
     and Use it. Making it the company's own is on the preview, after seeing it. Expects: $slug, $template, $key. --}}
<div class="cb-bookrow cb-tplrow" wire:key="{{ $key }}-{{ $slug }}">
    <span>
        <b>{{ $template['name'] }}</b>
        <br><span class="cb-dim">{{ $template['description'] }}</span>
        @include('livewire.forms.partials.template-standard', ['standard' => $template['standard'] ?? []])
    </span>
    <span class="cb-dim">{{ count($template['fields']) }} {{ Str::plural('field', count($template['fields'])) }}</span>
    <span class="cb-tplrow__actions">
        <a class="cb-btn cb-btn--quiet cb-btn--sm" href="{{ route('teams.forms.templates.library', [$team, $slug]) }}" aria-label="Preview: {{ $template['name'] }}">Preview</a>
        <button class="cb-btn cb-btn--primary cb-btn--sm" wire:click="useTemplate('{{ $slug }}')" aria-label="Use it: the {{ $template['name'] }} template">Use it</button>
    </span>
</div>
