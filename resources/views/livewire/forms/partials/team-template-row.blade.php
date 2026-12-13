{{-- One of the company's own templates (T5): Preview and Use it, and Remove in the company's own list. Expects:
     $template (FormTemplate), $key; optional $removable. --}}
@php $count = count($template->payload['fields'] ?? []); @endphp
<div class="cb-bookrow cb-tplrow" wire:key="{{ $key }}-{{ $template->id }}">
    <span>
        <b>{{ $template->name }}</b>
        <br><span class="cb-dim">{{ $template->description ?: $team->name."'s own template" }}</span>
    </span>
    <span class="cb-dim">{{ $count }} {{ Str::plural('field', $count) }}</span>
    <span class="cb-tplrow__actions">
        <a class="cb-btn cb-btn--quiet cb-btn--sm" href="{{ route('teams.forms.templates.company', [$team, $template]) }}" aria-label="Preview: {{ $template->name }}">Preview</a>
        <button class="cb-btn cb-btn--primary cb-btn--sm" wire:click="useTeamTemplate({{ $template->id }})" aria-label="Use it: the {{ $template->name }} template">Use it</button>
        @if (! empty($removable))
            <button class="cb-btn cb-btn--quiet cb-btn--sm cb-btn--danger-quiet" wire:click="deleteTeamTemplate({{ $template->id }})" aria-label="Remove the {{ $template->name }} template" wire:confirm="Remove this template? Forms already made from it are untouched.">Remove</button>
        @endif
    </span>
</div>
