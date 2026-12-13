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
                @include('livewire.forms.partials.template-row', ['slug' => $suggested, 'template' => $suggestedTemplate, 'key' => 'suggested', 'canEdit' => $canEdit])
            </div>
        </section>
    @endif

    @if ($forYou !== [])
        <section class="cb-sec" aria-labelledby="for-you-title">
            <div class="cb-sec__head"><h2 id="for-you-title">For your business</h2></div>
            @php
                $where = $team->name.' is in the '.$journey['stage_name'].' stage on InfoDot'
                    .($journey['level'] && $journey['level_name'] ? ', level '.$journey['level'].': '.$journey['level_name'] : '').'.';
                $about = Str::lcfirst(rtrim(\App\Services\InfoDot\CompanyJourney::STAGES[$journey['stage']], '.'));
            @endphp
            <p class="cb-tplwhy">{{ $where }} These templates are made for {{ $about }}.</p>
            <div class="cb-register">
                @foreach ($forYou as $slug => $template)
                    @include('livewire.forms.partials.template-row', ['slug' => $slug, 'template' => $template, 'key' => 'foryou', 'canEdit' => $canEdit])
                @endforeach
            </div>
        </section>
    @endif

    @if ($recent !== [])
        <section class="cb-sec" aria-labelledby="recent-title">
            <div class="cb-sec__head"><h2 id="recent-title">Recently used</h2></div>
            <div class="cb-register">
                @foreach ($recent as $use)
                    @if ($use['template'])
                        @include('livewire.forms.partials.template-row', ['slug' => $use['slug'], 'template' => $use['template'], 'key' => 'recent', 'canEdit' => $canEdit])
                    @else
                        @include('livewire.forms.partials.team-template-row', ['template' => $use['company'], 'key' => 'recent', 'canEdit' => $canEdit, 'editingId' => null])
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
                    @include('livewire.forms.partials.team-template-row', ['template' => $template, 'key' => 'tt', 'removable' => true, 'canEdit' => $canEdit, 'editingId' => $editingId])
                @endforeach
            </div>
        </section>
    @endif

    @foreach ($builtIns as $group => $templates)
        <section class="cb-sec" aria-labelledby="group-{{ Str::slug($group) }}">
            <div class="cb-sec__head"><h2 id="group-{{ Str::slug($group) }}">{{ $group }}</h2></div>
            <div class="cb-register">
                @foreach ($templates as $slug => $template)
                    @include('livewire.forms.partials.template-row', ['slug' => $slug, 'template' => $template, 'key' => 'bt', 'canEdit' => $canEdit])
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
