<div>
    <div class="cb-pagehead">
        <div>
            <h1 class="cb-h1">Respondents' data</h1>
            <p class="cb-sub">When someone asks what {{ $team->name }} holds about them, or asks for it to be erased: find their copies across every form, export them, or erase them.</p>
        </div>
        <a href="{{ route('teams.forms', $team) }}" class="cb-btn cb-btn--quiet">← Back to the book</a>
    </div>

    @if (session('status'))
        <p class="cb-note" role="status">{{ session('status') }}</p>
    @endif

    <section class="cb-sec">
        <div class="cb-sec__head"><h2>Find a person</h2></div>
        <label class="cb-label" for="people-term">Their email address, phone number or name (at least 3 characters)</label>
        <input id="people-term" type="search" class="dsr-filter" wire:model.live.debounce.400ms="term" autocomplete="off" style="max-width:520px;">

        @if ($searched)
            <p class="cb-sub" style="margin-top:12px;" role="status">
                {{ $found->count() }} {{ \Illuminate\Support\Str::plural('copy', $found->count()) }} mention “{{ $term }}”@if ($found->count() >= 200) (showing the first 200; export and erase cover all)@endif.
            </p>

            @if ($found->isNotEmpty())
                <div class="cb-register" style="margin:10px 0 16px;">
                    @foreach ($found as $copy)
                        <div class="cb-bookrow" style="grid-template-columns:150px minmax(0,1fr) 170px;" wire:key="p-{{ $copy->id }}">
                            <span class="cb-mono">FRM-{{ str_pad((string) $copy->form_id, 3, '0', STR_PAD_LEFT) }}/{{ $copy->id }}</span>
                            <span>{{ $copy->form?->title }}</span>
                            <span class="cb-dim">{{ optional($copy->submitted_at)->format('j M Y, H:i') }}</span>
                        </div>
                    @endforeach
                </div>

                <div style="display:flex;flex-wrap:wrap;gap:18px;align-items:flex-end;">
                    <button type="button" class="cb-btn" wire:click="export">Export these copies (JSON)</button>

                    <div>
                        <label class="cb-label" for="people-erase">To erase them, files and signatures included, type ERASE</label>
                        <div style="display:flex;gap:8px;">
                            <input id="people-erase" type="text" class="cb-input" wire:model="confirmErase" autocomplete="off" style="max-width:140px;">
                            <button type="button" class="cb-btn" style="color:var(--cb-stamp-red);" wire:click="erase">Erase</button>
                        </div>
                        @error('confirmErase')<p class="cb-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                </div>
                <p class="cb-help" style="margin-top:10px;">A search matches text inside answers, so check the list is the right person before erasing. Erasure cannot be undone; encrypted backups keep a copy until they roll over.</p>
            @endif
        @endif
    </section>

    <section class="cb-sec">
        <div class="cb-sec__head"><h2>Record of what was done with respondents' data</h2></div>
        @if ($events->isEmpty())
            <p class="cb-dim">Nothing yet. Exports, downloads, deletions, erasures, stamps and retention sweeps appear here.</p>
        @else
            <div class="cb-scroll" tabindex="0" role="region" aria-label="Audit trail">
                <table class="cb-table">
                    <thead><tr><th>When</th><th>Who</th><th>What</th><th>Form</th><th>Detail</th></tr></thead>
                    <tbody>
                        @foreach ($events as $event)
                            <tr>
                                <td class="cb-dim">{{ $event->created_at?->format('j M Y, H:i') }}</td>
                                <td>{{ $event->user?->name ?? 'System' }}</td>
                                <td>{{ str_replace(['.', '_'], ' ', $event->action) }}</td>
                                <td>{{ $event->form_id ? ($formTitles[$event->form_id] ?? 'deleted form') : '—' }}</td>
                                <td class="cb-dim">{{ collect($event->meta ?? [])->map(fn ($v, $k) => str_replace('_', ' ', $k).': '.(is_scalar($v) ? $v : '…'))->implode(' · ') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
