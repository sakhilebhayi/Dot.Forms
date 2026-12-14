{{-- A template shown as the form it makes (connected template library T5). The fields are the ones "Use it" would
     save (TemplatePreview), drawn with the published document's own partials and switched off: nothing here is kept. --}}
@php
    $standard = $template['standard'] ?? [];
    $place = \App\Support\FormTemplates::JURISDICTIONS[$standard['jurisdiction'] ?? ''] ?? null;
    $questions = collect($fields)->whereNotNull('number')->count();
    $basedOn = isset($company) && is_array($company->payload['based_on'] ?? null) ? $company->payload['based_on'] : null;
    $basedLine = $basedOn ? 'Based on the official '.($basedOn['name'] ?? 'template').(! empty($basedOn['version']) ? ', version '.$basedOn['version'] : '') : null;
    $useRoute = isset($company)
        ? route('teams.forms.templates.company.use', [$team, $company])
        : route('teams.forms.templates.library.use', [$team, $slug]);
@endphp
<x-app-layout :title="$template['name'].' template'">
    <div class="cb-pagehead">
        <div>
            <p class="cb-kicker">{{ isset($company) ? $team->name."'s own template" : 'Master template · '.($template['group'] ?? 'Forms') }}</p>
            <h1 class="cb-h1">{{ $template['name'] }}</h1>
            @if (! empty($template['description']))
                <p class="cb-sub">{{ $template['description'] }}</p>
            @endif
            @php
                $suggested = \App\Services\FormTemplateService::approvalStepLabels($template);
            @endphp
            @if ($suggested !== [])
                <p class="cb-hint" style="margin:6px 0 0;">Suggests approval in {{ count($suggested) }} {{ count($suggested) === 1 ? 'step' : 'steps' }}: {{ implode(', then ', $suggested) }}. You choose the people after you start from it.</p>
            @endif
        </div>
        <a href="{{ route('teams.forms.templates', $team) }}" class="cb-btn cb-btn--quiet">← All templates</a>
        @if ($canUse)
            <form method="POST" action="{{ $useRoute }}">
                @csrf
                <button type="submit" class="cb-btn cb-btn--primary">Start from it</button>
            </form>
        @endif
        @if ($canEdit && ! isset($company))
            <form method="POST" action="{{ route('teams.forms.templates.library.copy', [$team, $slug]) }}">
                @csrf
                <button type="submit" class="cb-btn">Make it ours</button>
            </form>
        @endif
    </div>

    <p class="cb-preview-meta">
        {{ $questions }} {{ Str::plural('question', $questions) }}
        @if ($place) · {{ $place }} @endif
        @if (! empty($standard['version'])) · Version {{ $standard['version'] }} @endif
        @if (! empty($standard['reviewed_on'])) · Reviewed {{ \Illuminate\Support\Carbon::parse($standard['reviewed_on'])->format('j F Y') }} @endif
        @if ($basedLine) · {{ $basedLine }} @endif
    </p>
    @if (! empty($standard['notice']))
        <p class="cb-note cb-preview-notice">{{ $standard['notice'] }}</p>
    @endif

    <section class="cb-desk cb-preview" aria-label="The form as people will see it">
        <div class="cb-doc cb-doc--carbon">
            <div class="cb-doc__head">
                <h1>{{ $template['name'] }}</h1>
                <span class="cb-serial">Preview</span>
            </div>
            <p class="cb-doc__meta">{{ $team->name }}</p>
            @if (! empty($template['description']))
                <p class="cb-doc__desc">{{ $template['description'] }}</p>
            @endif

            <fieldset class="cb-preview__fields" disabled>
                <legend class="cb-sr">The questions, switched off in this preview</legend>
                @foreach ($fields as $item)
                    @php $field = $item['field']; @endphp
                    @if ($item['page'] !== null)
                        <p class="cb-preview__page"><span>Page {{ $item['page'] }}</span></p>
                    @elseif ($item['number'] === null)
                        @include('livewire.forms.partials.element-display', ['field' => $field])
                    @else
                        <div class="cb-q">
                            <span class="cb-q__no">{{ str_pad((string) $item['number'], 2, '0', STR_PAD_LEFT) }}</span>
                            @include('livewire.forms.partials.field-input', ['field' => $field])
                            @if ($item['when'])
                                <p class="cb-q__when">{{ $item['when'] }}</p>
                            @endif
                        </div>
                    @endif
                @endforeach
            </fieldset>
        </div>
    </section>
</x-app-layout>
