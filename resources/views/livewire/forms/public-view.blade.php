@php
    use App\Support\FieldTypes;

    $consentLabel = $form->settings['consent_label'] ?? 'I consent to processing my submitted data.';
    $customCss = $form->settings['custom_css'] ?? '';
    $isConversational = (bool) ($form->settings['conversational_mode'] ?? false);
    // Filtered once here (rather than skipped mid-loop) so conversational
    // mode's step index/total stay a contiguous 0..N-1 over what the
    // respondent can actually see -- a field hidden by conditional logic
    // doesn't leave a gap or count toward the total.
    $orderedFields = $form->fields->sortBy('order')
        ->filter(fn ($field) => $this->isFieldVisible($field))
        ->values();

    // What actually renders: structural breaks and hidden values never do; content
    // elements render unboxed and unnumbered (R-31).
    $renderFields = $orderedFields
        ->reject(fn ($field) => $field->type === FieldTypes::PAGE_BREAK || $field->type === 'hidden')
        ->values();

    // The standard document splits into pages at each break (R-30 Phase 2).
    $pages = [[]];
    foreach ($orderedFields as $field) {
        if ($field->type === FieldTypes::PAGE_BREAK) {
            if ($pages[count($pages) - 1] !== []) {
                $pages[] = [];
            }

            continue;
        }
        if ($field->type === 'hidden') {
            continue;
        }
        $pages[count($pages) - 1][] = $field;
    }
    $pages = array_values(array_filter($pages, fn ($page) => $page !== []));
    $pages = $pages === [] ? [[]] : $pages;
    $pageCount = count($pages);

    $logoUrl = $form->logo_path ? asset('storage/' . $form->logo_path) : null;
    $serial = 'FRM-' . str_pad((string) $form->id, 3, '0', STR_PAD_LEFT);
    $questionNo = 0;

    // Theme studio (R-30 Phase 4): preset class + the master's accent and width as
    // inline custom properties. Legacy theme values map onto the presets.
    $preset = $form->settings['theme_preset']
        ?? ['light' => 'carbon', 'dark' => 'midnight', 'brand' => 'letterhead'][$form->settings['theme'] ?? 'light']
        ?? 'carbon';
    $preset = in_array($preset, ['carbon', 'midnight', 'letterhead', 'plain'], true) ? $preset : 'carbon';
    $accent = (string) ($form->settings['brand_color'] ?? '');
    $accent = preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? $accent : null;
    $docWidth = ['narrow' => '560px', 'standard' => '660px', 'wide' => '780px'][$form->settings['doc_width'] ?? 'standard'] ?? '660px';
    $docStyle = '--cbd-width: '.$docWidth.';'.($accent ? ' --cbd-accent: '.$accent.';' : '');

    // Landing presentation (R-31 Phase 3): a cover fronts the document; "Begin" opens it.
    // After a failed submit (or once submitted) the document opens straight away so
    // nothing — least of all an error — can hide behind the cover.
    $isLanding = (($form->settings['presentation'] ?? 'document') === 'landing');
    $coverUrl = filled($form->settings['cover_path'] ?? null) ? asset('storage/'.$form->settings['cover_path']) : null;
    $questionCount = $renderFields->filter(fn ($field) => FieldTypes::collectsAnswer($field->type))->count();
    $openedInit = (! $isLanding || $submitted || $errors->any()) ? 'true' : 'false';

    // Completion screen (R-31 Phase 3): owner title, optional onward link and
    // "submit another". The link only renders when it is a plain http(s) URL.
    $completionTitle = trim((string) ($form->settings['completion_title'] ?? ''));
    $showAnother = (bool) ($form->settings['completion_show_another'] ?? false);
    $redirectUrl = (string) ($form->settings['completion_redirect_url'] ?? '');
    $redirectUrl = \Illuminate\Support\Str::startsWith($redirectUrl, ['http://', 'https://']) ? $redirectUrl : null;
    $redirectLabel = trim((string) ($form->settings['completion_redirect_label'] ?? '')) ?: 'Continue';
@endphp

@if (! empty($customCss))
    <style id="form-custom-css"></style>
    <script type="application/json" id="form-custom-css-data">@json(['css' => $customCss])</script>
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        const customCssData = JSON.parse(document.getElementById('form-custom-css-data').textContent || '{"css":""}');
        document.getElementById('form-custom-css').textContent = customCssData.css || '';
    </script>
@endif

@php
    // EA-2 (F-02/F-03): closed, not yet open, full or withdrawn -- said plainly, before
    // anything else. A copy just lodged still shows its receipt.
    $availability = $submitted ? null : $this->availabilityState();
@endphp

@if ($availability !== null)
    <div class="cb-doc cb-doc--{{ $preset }}" style="{{ $docStyle }}">
        <div class="cb-doc__head">
            <h1>{{ $form->title }}</h1>
            <span class="cb-serial">{{ $serial }}</span>
        </div>
        <p class="cb-doc__meta">{{ $form->team?->name ?? config('app.name') }}</p>
        <div class="cb-doc__done" role="status">
            <span class="cb-stamp cb-stamp--landed">{{ $availability === \App\Support\FormAvailability::NOT_YET_OPEN ? 'NOT YET OPEN' : ($availability === \App\Support\FormAvailability::FULL ? 'FULL' : 'CLOSED') }}</span>
            <p>{{ \App\Support\FormAvailability::message($availability) }}</p>
            @if ($availability === \App\Support\FormAvailability::NOT_YET_OPEN && ($opensAt = \App\Support\FormAvailability::moment($form->settings['open_at'] ?? null)))
                <p class="cb-receipt">Opens {{ $opensAt->format('j M Y, H:i') }} (South Africa time)</p>
            @endif
        </div>
    </div>
@elseif (! $this->passwordSatisfied())
    {{-- The gate (R-30 publishing controls): nothing of the document renders until the
         password the owner set is given. Enforced again server-side at submit. --}}
    <div class="cb-doc cb-doc--{{ $preset }}" style="{{ $docStyle }}">
        <div class="cb-doc__head">
            <h1>{{ $form->title }}</h1>
            <span class="cb-serial">{{ $serial }}</span>
        </div>
        <p class="cb-doc__meta">{{ $form->team?->name ?? config('app.name') }}</p>

        <form wire:submit="unlock">
            <div class="cb-q cb-pagein" style="max-width: 430px;">
                <label for="form-password">This form is protected</label>
                <p class="cb-help">Enter the password its owner gave you.</p>
                <input id="form-password" type="password" wire:model="accessPassword" autocomplete="off">
                @error('accessPassword')<p class="cb-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="cb-doc__foot">
                <button type="submit" class="cb-btn cb-btn--primary" wire:loading.attr="disabled" wire:target="unlock">Open the form</button>
            </div>
        </form>
    </div>
@else
{{-- Known limitation: x-data's `total` is only evaluated once on init, so if
     conversational_mode and conditional logic are both used together, a mid-fill
     visibility change won't retarget Alpine's step bounds until the page reloads.
     `showAll` opens every page after a failed submit so no error can hide. --}}
<div class="cb-doc cb-doc--{{ $preset }}" style="{{ $docStyle }}" x-data="{ submitted: @entangle('submitted'), step: 0, conversational: {{ $isConversational ? 'true' : 'false' }}, total: {{ $renderFields->count() }}, page: 0, pages: {{ $pageCount }}, showAll: {{ $errors->any() ? 'true' : 'false' }}, opened: {{ $openedInit }} }" @cb-errors.window="showAll = true">
    @if ($isLanding && ! $submitted)
        <div class="cb-cover" x-show="!opened" @if ($openedInit === 'true') x-cloak @endif>
            @if ($coverUrl)
                <img class="cb-cover__img" src="{{ $coverUrl }}" alt="">
            @endif
            @if ($logoUrl)
                <img src="{{ $logoUrl }}" alt="{{ $form->title }} logo" style="height:40px;width:auto;margin-bottom:18px;">
            @endif
            <div class="cb-cover__kicker">
                <span>{{ $form->team?->name ?? config('app.name') }}</span>
                <span class="cb-serial">{{ $serial }}</span>
            </div>
            <h1 class="cb-cover__title">{{ $form->title }}</h1>
            @if ($form->description)
                <p class="cb-cover__desc">{{ $form->description }}</p>
            @endif
            <div class="cb-cover__begin">
                <button type="button" class="cb-btn cb-btn--primary" @click="opened = true">Begin →</button>
                <span class="cb-cover__count">{{ $questionCount }} {{ \Illuminate\Support\Str::plural('question', $questionCount) }}</span>
            </div>
        </div>
    @endif

    <div @if ($isLanding && ! $submitted) class="cb-pagein" x-show="opened" @if ($openedInit === 'false') x-cloak @endif @endif>
    @if ($logoUrl)
        <img src="{{ $logoUrl }}" alt="{{ $form->title }} logo" style="height:40px;width:auto;margin-bottom:18px;">
    @endif

    <div class="cb-doc__head">
        <h1>{{ $form->title }}</h1>
        <span class="cb-serial">{{ $serial }}</span>
    </div>
    <p class="cb-doc__meta">
        {{ $form->team?->name ?? config('app.name') }}
        @if ($isConversational && $renderFields->count() > 0 && ! $submitted)
            · <span x-text="(step + 1) + ' of ' + total"></span>
        @elseif ($pageCount > 1 && ! $submitted)
            · <span x-show="!showAll" x-text="'page ' + (page + 1) + ' of ' + pages"></span>
        @endif
    </p>

    @if ($isConversational && $renderFields->count() > 1)
        <div class="cb-progress" role="progressbar" aria-label="Form progress" aria-valuemin="1" aria-valuemax="{{ $renderFields->count() }}" x-bind:aria-valuenow="step + 1" x-show="!submitted">
            <div class="cb-progress__fill" x-bind:style="'transform: scaleX(' + ((step + 1) / total) + ')'"></div>
        </div>
    @elseif ($pageCount > 1)
        <div class="cb-progress" role="progressbar" aria-label="Form progress" aria-valuemin="1" aria-valuemax="{{ $pageCount }}" x-bind:aria-valuenow="page + 1" x-show="!showAll && !submitted">
            <div class="cb-progress__fill" x-bind:style="'transform: scaleX(' + ((page + 1) / pages) + ')'"></div>
        </div>
    @endif

    @if ($form->description)
        <p class="cb-doc__desc">{{ $form->description }}</p>
    @endif

    @if ($submitted)
        <div class="cb-doc__done">
            <span class="cb-stamp cb-stamp--ok cb-stamp--landed">RECEIVED</span>
            @if ($completionTitle !== '')
                <h2>{{ $completionTitle }}</h2>
            @endif
            <p>{{ $form->settings['confirmation_message'] ?? 'Thanks for your submission.' }}</p>

            @if ($submittedQuizScore !== null && $submittedQuizMax !== null)
                <p style="margin-top:10px;">Your Score: <strong>{{ $submittedQuizScore }} / {{ $submittedQuizMax }}</strong></p>
            @endif

            <p class="cb-receipt">{{ $serial }} · lodged {{ $receiptAt ?? now()->format('j M Y, H:i') }} · your copy</p>

            @if ($redirectUrl || $showAnother)
                <div class="cb-doc__done-actions">
                    @if ($redirectUrl)
                        <a class="cb-btn cb-btn--primary" href="{{ $redirectUrl }}" rel="noopener">{{ $redirectLabel }}</a>
                    @endif
                    @if ($showAnother)
                        <a class="cb-btn" href="{{ route('forms.public', ['slug' => $form->slug]) }}">Submit another response</a>
                    @endif
                </div>
            @endif
        </div>
    @else
        <form wire:submit="submit">
            <input type="text" wire:model="website" style="display:none;" tabindex="-1" autocomplete="off" aria-hidden="true">

            @if ($isConversational)
                @foreach ($renderFields as $field)
                    @if (FieldTypes::isDisplay($field->type))
                        <div class="cb-pagein" x-show="step === {{ $loop->index }}" x-cloak wire:key="q-{{ $field->id }}">
                            @include('livewire.forms.partials.element-display', ['field' => $field])
                            <div style="display:flex;gap:8px;margin:12px 0 18px;">
                                @if (! $loop->first)<button type="button" class="cb-btn cb-btn--sm" @click="step = Math.max(step - 1, 0)">← Back</button>@endif
                                @if (! $loop->last)<button type="button" class="cb-btn cb-btn--primary cb-btn--sm" @click="step = Math.min(step + 1, total - 1)">Next →</button>@endif
                            </div>
                        </div>
                        @continue
                    @endif
                    <div class="cb-q cb-pagein" x-show="step === {{ $loop->index }}" x-cloak wire:key="q-{{ $field->id }}">
                        <span class="cb-q__no">{{ str_pad((string) ($loop->index + 1), 2, '0', STR_PAD_LEFT) }}</span>
                        @include('livewire.forms.partials.field-input', ['field' => $field])

                        <div style="display:flex;gap:8px;margin-top:12px;">
                            @if (! $loop->first)
                                <button type="button" class="cb-btn cb-btn--sm" @click="step = Math.max(step - 1, 0)">← Back</button>
                            @endif
                            @if (! $loop->last)
                                <button type="button" class="cb-btn cb-btn--primary cb-btn--sm" @click="step = Math.min(step + 1, total - 1)">Next →</button>
                            @endif
                        </div>
                    </div>
                @endforeach
            @else
                @foreach ($pages as $pageIndex => $pageFields)
                    <div @if ($pageCount > 1) class="cb-pagein" x-show="showAll || page === {{ $pageIndex }}" x-cloak @endif wire:key="page-{{ $pageIndex }}">
                        @foreach ($pageFields as $field)
                            @if (FieldTypes::isDisplay($field->type))
                                <div wire:key="q-{{ $field->id }}">
                                    @include('livewire.forms.partials.element-display', ['field' => $field])
                                </div>
                                @continue
                            @endif
                            @php $questionNo++; @endphp
                            <div class="cb-q" wire:key="q-{{ $field->id }}">
                                <span class="cb-q__no">{{ str_pad((string) $questionNo, 2, '0', STR_PAD_LEFT) }}</span>
                                @include('livewire.forms.partials.field-input', ['field' => $field])
                            </div>
                        @endforeach
                    </div>
                @endforeach

                @if ($pageCount > 1)
                    <div style="display:flex;gap:8px;margin:4px 0 16px;" x-show="!showAll" x-cloak>
                        <button type="button" class="cb-btn cb-btn--sm" x-show="page > 0" @click="page = Math.max(page - 1, 0)">← Back</button>
                        <button type="button" class="cb-btn cb-btn--primary cb-btn--sm" x-show="page < pages - 1" @click="page = Math.min(page + 1, pages - 1)">Next page →</button>
                    </div>
                @endif
            @endif

            @if ($form->settings['consent_required'] ?? false)
                <label class="cb-choice" style="margin:4px 0 0;">
                    <input type="checkbox" wire:model="consentAccepted">
                    <span>{{ $consentLabel }}</span>
                </label>
                @error('consentAccepted')<p class="cb-error" role="alert">{{ $message }}</p>@enderror
            @endif

            @if ($siteKey = \App\Support\HumanCheck::siteKey())
                {{-- EA-2 (S-20): the optional human check, only when the owner switched it on. --}}
                <div wire:ignore style="margin:12px 0 0;"
                    x-data
                    x-init="(() => {
                        const draw = () => window.turnstile.render($el, { sitekey: @js($siteKey), callback: (t) => $wire.set('challengeToken', t, false) });
                        if (window.turnstile) { draw(); return; }
                        const s = document.createElement('script');
                        s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
                        s.async = true; s.onload = draw; document.head.appendChild(s);
                    })()"></div>
                @error('challengeToken')<p class="cb-error" role="alert">{{ $message }}</p>@enderror
            @endif

            @error('website')<p class="cb-error" role="alert">{{ $message }}</p>@enderror

            <div class="cb-doc__foot"
                x-bind:style="(conversational && step < total - 1) || (!conversational && !showAll && pages > 1 && page < pages - 1) ? 'display:none' : ''">
                <button type="submit" class="cb-btn cb-btn--primary" wire:loading.attr="disabled" wire:target="submit">
                    <span wire:loading.remove wire:target="submit">Submit</span>
                    <span wire:loading wire:target="submit">Lodging…</span>
                </button>
            </div>
            @php
                // EA-3 (D-04): who receives the answers, what else is recorded, for how long,
                // and where the full notice is -- said on the document itself.
                $owner = $form->team?->name ?? 'the form owner';
                $sharesOnward = $form->integrations()->where('status', 'active')->exists();
                $keepDays = (int) ($form->settings['retention_days'] ?? 0);
                $noticeUrl = (string) ($form->settings['privacy_url'] ?? '');
                $noticeUrl = \Illuminate\Support\Str::startsWith($noticeUrl, ['https://', 'http://']) ? $noticeUrl : route('policy.show');
            @endphp
            <p class="cb-help cb-doc__notice">
                {{ $owner }} receives your answers{{ $sharesOnward ? ' and passes them to services it has connected' : '' }}.
                With each copy Dot.Forms also records the time, your IP address and your browser (reduced after {{ (int) config('dotforms.forms.device_data_days', 30) }} days).
                @if ($keepDays > 0) Your copy is deleted after {{ $keepDays }} days. @endif
                <a href="{{ $noticeUrl }}" target="_blank" rel="noopener">Privacy notice</a>
                · <button type="button" class="cb-linkbtn" x-on:click="(() => { try { localStorage.removeItem('dotforms-draft-' + @js($form->slug)); } catch (e) {} window.location.reload(); })()">Forget my unsent answers on this device</button>
            </p>
        </form>
    @endif
    </div>
</div>
@endif

@if (! $isPreview)
    @script
    <script>
    // R-30 leftovers: draft safety and the funnel's "started" mark. The draft lives
    // only in this browser (localStorage), restores on reload, skips anything large
    // (a drawn signature), and is torn up once the copy is lodged. Storage can be
    // absent or full, so every touch is wrapped. The IIFE matters: Livewire hands
    // this body to Alpine's expression evaluator, where a bare `const` cannot parse.
    // EA-9 (N-U1, N-A2, N-A3): after a failed submit every page opens (an error must never hide on another page), each
    // field in error says so to assistive technology (aria-invalid, aria-describedby) and focus moves to the first one.
    // Registered once per page load; the guard stops a second copy when Livewire re-initialises this block.
    (() => {
    if (! window.__cbErrorHook) {
        window.__cbErrorHook = true;
        Livewire.hook('morphed', () => {
            document.querySelectorAll('[aria-invalid]').forEach((el) => { el.removeAttribute('aria-invalid'); el.removeAttribute('aria-describedby'); });
            const errors = document.querySelectorAll('.cb-error[role=alert]');
            errors.forEach((p) => {
                const input = p.dataset.for ? document.getElementById(p.dataset.for) : null;
                if (input) { input.setAttribute('aria-invalid', 'true'); input.setAttribute('aria-describedby', p.id); }
            });
            if (errors.length === 0) { return; }
            window.dispatchEvent(new CustomEvent('cb-errors'));
            requestAnimationFrame(() => {
                const target = document.querySelector('[aria-invalid=true]') || errors[0];
                if (target && ! target.matches('input,select,textarea,button')) { target.setAttribute('tabindex', '-1'); }
                target?.focus?.();
            });
        });
    }
    })();

    (() => {
        const draftKey = 'dotforms-draft-' + @js($form->slug);

        // EA-3 (D-07): a draft older than a day is dropped, so the next person on a
        // shared device does not find the last respondent's answers.
        const maxAgeMs = 24 * 60 * 60 * 1000;

        try {
            const stored = JSON.parse(localStorage.getItem(draftKey) || 'null');
            const fresh = stored && stored.savedAt && (Date.now() - stored.savedAt) < maxAgeMs;
            const saved = fresh ? stored.answers : null;

            if (stored && ! fresh) {
                localStorage.removeItem(draftKey);
            }

            if (saved && ! $wire.submitted) {
                for (const [id, value] of Object.entries(saved)) {
                    const current = $wire.answers[id];

                    if (value !== null && value !== '' && (current === null || current === '' || current === undefined)) {
                        $wire.set('answers.' + id, value, false);
                    }
                }
            }
        } catch (e) {}

        let draftTimer = null;
        let startedPinged = false;

        const saveDraft = () => {
            try {
                if ($wire.submitted) return;

                const snapshot = {};

                for (const [id, value] of Object.entries($wire.answers)) {
                    if (typeof value === 'string' && value.length > 2000) continue;
                    snapshot[id] = value;
                }

                localStorage.setItem(draftKey, JSON.stringify({ savedAt: Date.now(), answers: snapshot }));
            } catch (e) {}
        };

        document.addEventListener('input', () => {
            if (! startedPinged) {
                startedPinged = true;
                $wire.markStarted();
            }

            clearTimeout(draftTimer);
            draftTimer = setTimeout(saveDraft, 600);
        });

        $wire.$watch('submitted', (value) => {
            if (value) {
                try { localStorage.removeItem(draftKey); } catch (e) {}
            }
        });
    })();
    </script>
    @endscript
@endif
