{{-- One of the company's own templates (T5): Preview and Use it; in the company's own list also Rename and Remove, and
     the rename form in place of the row while it is open. A copy of an official template says which one it came from.
     Expects: $template (FormTemplate), $key; optional $removable; $canEdit; $editingId. --}}
@php
    $count = count($template->payload['fields'] ?? []);
    $basedOn = is_array($template->payload['based_on'] ?? null) ? $template->payload['based_on'] : null;
    $basedLine = $basedOn ? 'Based on the official '.($basedOn['name'] ?? 'template').(! empty($basedOn['version']) ? ', version '.$basedOn['version'] : '') : null;
@endphp
@if (! empty($removable) && $canEdit && $editingId === $template->id)
    <form class="cb-bookrow cb-tpledit" wire:key="{{ $key }}-{{ $template->id }}-edit" wire:submit="saveTeamTemplate">
        <div class="cb-field">
            <label class="cb-label" for="tpl-name">Name</label>
            <input id="tpl-name" type="text" class="cb-input" wire:model="editName" maxlength="160" required autofocus>
            @error('editName')<p class="cb-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="cb-field">
            <label class="cb-label" for="tpl-description">What it is for <span class="cb-dim">(optional)</span></label>
            <input id="tpl-description" type="text" class="cb-input" wire:model="editDescription" maxlength="300">
            @error('editDescription')<p class="cb-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <span class="cb-tplrow__actions">
            <button type="submit" class="cb-btn cb-btn--primary cb-btn--sm">Save</button>
            <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" wire:click="cancelEdit">Cancel</button>
        </span>
    </form>
@else
<div class="cb-bookrow cb-tplrow" wire:key="{{ $key }}-{{ $template->id }}">
    <span>
        <b>{{ $template->name }}</b>
        <br><span class="cb-dim">{{ $template->description ?: $team->name."'s own template" }}</span>
        @if ($basedLine)
            @include('livewire.forms.partials.template-standard', ['standard' => $basedOn])
            <br><small class="cb-dim">{{ $basedLine }}</small>
        @endif
    </span>
    <span class="cb-dim">{{ $count }} {{ Str::plural('field', $count) }}</span>
    <span class="cb-tplrow__actions">
        <a class="cb-btn cb-btn--quiet cb-btn--sm" href="{{ route('teams.forms.templates.company', [$team, $template]) }}" aria-label="Preview: {{ $template->name }}">Preview</a>
        <button class="cb-btn cb-btn--primary cb-btn--sm" wire:click="useTeamTemplate({{ $template->id }})" aria-label="Use it: the {{ $template->name }} template">Use it</button>
        @if (! empty($removable) && $canEdit)
            <button class="cb-btn cb-btn--quiet cb-btn--sm" wire:click="editTeamTemplate({{ $template->id }})" aria-label="Rename or describe the {{ $template->name }} template">Rename</button>
            <button class="cb-btn cb-btn--quiet cb-btn--sm cb-btn--danger-quiet" wire:click="deleteTeamTemplate({{ $template->id }})" aria-label="Remove the {{ $template->name }} template" wire:confirm="Remove this template? Forms already made from it are untouched.">Remove</button>
        @endif
    </span>
</div>
@endif
