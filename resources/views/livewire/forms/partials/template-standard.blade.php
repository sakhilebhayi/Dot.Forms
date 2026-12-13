{{-- A built-in template's jurisdiction and notice (template standard, T1). --}}
@php($line = collect([\App\Support\FormTemplates::JURISDICTIONS[$standard['jurisdiction'] ?? ''] ?? null, $standard['notice'] ?? null])->filter()->implode(' · '))
@if ($line !== '')
    <br><small class="cb-dim">{{ $line }}</small>
@endif
