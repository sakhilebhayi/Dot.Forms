<div>
    <div class="cb-pagehead">
        <div>
            <h1 class="cb-h1">Master templates</h1>
            <p class="cb-sub">Start from a form that already works — every one opens as a draft in the press.</p>
        </div>
        <a href="{{ route('teams.forms', $team) }}" class="cb-btn cb-btn--quiet">← Back to the book</a>
        <a href="{{ route('teams.forms.ai-builder', $team) }}" class="cb-btn">Set with AI instead</a>
    </div>

    @if (session('status'))
        <p class="cb-note" role="status">{{ session('status') }}</p>
    @endif

    <div class="cb-tplfind">
        <label class="cb-label" for="template-search">Find a template</label>
        <x-dot.filter-search id="template-search" name="search" wire:model.live.debounce.250ms="search" placeholder="Leave, invoice, complaint…" label="Find a template by name, what it is for, its group or a question in it" />
        <p class="cb-hint" role="status" aria-live="polite">
            @if (trim($search) !== '')
                {{ $found === 0 ? 'No template matches.' : ($found === 1 ? '1 template matches.' : $found.' templates match.') }}
            @endif
        </p>
    </div>

    @if ($suggestedTemplate && trim($search) === '')
        <section class="cb-sec" aria-labelledby="suggested-title">
            <div class="cb-sec__head"><h2 id="suggested-title">Suggested for your process step</h2></div>
            <div class="cb-register">
                @include('livewire.forms.partials.template-row', ['slug' => $suggested, 'template' => $suggestedTemplate, 'key' => 'suggested'])
            </div>
        </section>
    @endif

    @if ($recent !== [])
        <section class="cb-sec" aria-labelledby="recent-title">
            <div class="cb-sec__head"><h2 id="recent-title">Recently used</h2></div>
            <div class="cb-register">
                @foreach ($recent as $use)
                    @if ($use['template'])
                        @include('livewire.forms.partials.template-row', ['slug' => $use['slug'], 'template' => $use['template'], 'key' => 'recent'])
                    @else
                        @include('livewire.forms.partials.team-template-row', ['template' => $use['company'], 'key' => 'recent'])
                    @endif
                @endforeach
            </div>
        </section>
    @endif

    @if ($teamTemplates->isNotEmpty())
        <section class="cb-sec" aria-labelledby="own-title">
            <div class="cb-sec__head"><h2 id="own-title">{{ $team->name }}'s own templates</h2></div>
            <div class="cb-register">
                @foreach ($teamTemplates as $template)
                    @include('livewire.forms.partials.team-template-row', ['template' => $template, 'key' => 'tt', 'removable' => true])
                @endforeach
            </div>
        </section>
    @endif

    @foreach ($builtIns as $group => $templates)
        <section class="cb-sec" aria-labelledby="group-{{ Str::slug($group) }}">
            <div class="cb-sec__head"><h2 id="group-{{ Str::slug($group) }}">{{ $group }}</h2></div>
            <div class="cb-register">
                @foreach ($templates as $slug => $template)
                    @include('livewire.forms.partials.template-row', ['slug' => $slug, 'template' => $template, 'key' => 'bt'])
                @endforeach
            </div>
        </section>
    @endforeach

    @if ($found === 0 && trim($search) !== '')
        <div class="cb-tplempty">
            <p>No template matches “{{ Str::limit(trim($search), 40) }}”. Try a shorter word, or set the form with AI.</p>
            <button type="button" class="cb-btn cb-btn--sm" wire:click="$set('search', '')">Clear the search</button>
        </div>
    @endif
</div>
