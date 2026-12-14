<div>
    <div class="cb-pagehead">
        <div>
            <h1 class="cb-h1">Copies</h1>
            <p class="cb-sub"><span class="cb-serial">FRM-{{ str_pad((string) $form->id, 3, '0', STR_PAD_LEFT) }}</span> · {{ $form->title }}</p>
        </div>
        <a href="{{ route('teams.forms.builder', ['team' => $team, 'form' => $form]) }}" class="cb-btn cb-btn--quiet">Open the master</a>
        <a href="{{ route('teams.forms.ai-analytics', ['team' => $team, 'form' => $form]) }}" class="cb-btn cb-btn--quiet">AI summary</a>
        <button wire:click="exportCsv" class="cb-btn">Export CSV</button>
        <button wire:click="exportExcel" class="cb-btn">Export Excel</button>
        @if ($canManage)
            <button wire:click="deleteSelected" wire:confirm="Delete selected submissions?" class="cb-btn cb-btn--quiet" style="color:var(--cb-stamp-red)">Delete Selected</button>
        @endif
    </div>

    @if (session('status'))
        <p class="cb-note" role="status">{{ session('status') }}</p>
    @endif

    <livewire:forms.export-status :team="$team" :form="$form" />

    <div style="display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1fr);gap:12px;margin:0 0 16px;">
        <div>
            <label class="cb-label" for="sub-search-submissions">Search submissions</label>
            <x-dot.filter-search id="sub-search-submissions" name="search" wire:model.live.debounce.300ms="search" placeholder="Search inside submission data" label="Search submissions" />
        </div>
        <div>
            <label class="cb-label" for="sub-status-filter">Show</label>
            <select id="sub-status-filter" class="cb-select" wire:model.live="statusFilter">
                <option value="all">Every copy</option>
                <option value="mine">Waiting for me</option>
                @foreach (\App\Models\FormSubmission::STATUS_LABELS as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div style="grid-column:1 / -1;">
            <span class="cb-label">Visible columns</span>
            <div style="display:flex;flex-wrap:wrap;gap:8px 18px;">
                @foreach ($fields as $field)
                    <label class="cb-check">
                        <input type="checkbox" wire:model.live="selectedFieldIds" value="{{ $field->id }}">
                        {{ $field->label }}
                    </label>
                @endforeach
            </div>
        </div>
    </div>

    <div class="cb-scroll" tabindex="0" role="region" aria-label="Copies of this form">
        <table class="cb-table cb-table--copies">
            <thead>
                <tr>
                    <th class="cb-pick">
                        <input aria-label="Select all submissions" type="checkbox" x-data @change="$wire.set('selectedSubmissionIds', $event.target.checked ? @js($submissions->pluck('id')->all()) : [])">
                    </th>
                    <th>Copy</th>
                    <th>Submitted</th>
                    <th>Status</th>
                    <th>Held by</th>
                    <th>Verdict</th>
                    @foreach ($shownFields as $field)
                        <th>{{ $field->label }}</th>
                    @endforeach
                    <th class="cb-actcell">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($submissions as $submission)
                    <tr wire:key="sub-{{ $submission->id }}">
                        <td class="cb-pick"><input aria-label="Select submission #{{ $submission->id }}" type="checkbox" wire:model.live="selectedSubmissionIds" value="{{ $submission->id }}"></td>
                        <td class="cb-copyno"><span class="cb-mono">FRM-{{ str_pad((string) $form->id, 3, '0', STR_PAD_LEFT) }}/{{ $submission->id }}</span></td>
                        <td class="cb-dim cb-when" data-label="Submitted">{{ optional($submission->submitted_at)->diffForHumans() }}</td>
                        <td data-label="Status">
                            @if ($canManage)
                            <select class="cb-select cb-select--cell" aria-label="Status of copy {{ $submission->id }}" wire:change="setStatus({{ $submission->id }}, $event.target.value)">
                                @foreach (\App\Models\FormSubmission::STATUS_LABELS as $value => $label)
                                    <option value="{{ $value }}" @selected($submission->status === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @else
                                {{ \App\Models\FormSubmission::STATUS_LABELS[$submission->status] ?? $submission->status }}
                            @endif
                        </td>
                        <td data-label="Held by">
                            @if ($canManage)
                            <select class="cb-select cb-select--cell" aria-label="Assignee of copy {{ $submission->id }}" wire:change="assign({{ $submission->id }}, $event.target.value || null)">
                                <option value="">Nobody</option>
                                @foreach ($assignees as $userId => $userName)
                                    <option value="{{ $userId }}" @selected($submission->assigned_to === $userId)>{{ $userName }}</option>
                                @endforeach
                            </select>
                            @else
                                {{ $assignees[$submission->assigned_to] ?? 'Nobody' }}
                            @endif
                        </td>
                        <td class="cb-verdict" data-label="Verdict">
                            @php $chain = $chains[$submission->id] ?? null; @endphp
                            @if ($chain)
                                @include('livewire.forms.partials.chain-row', ['chain' => $chain, 'submission' => $submission])
                            @elseif ($submission->decision)
                                <span class="cb-stamp @if ($submission->decision === 'approved') cb-stamp--ok @endif cb-stamp--landed" title="{{ $submission->decider?->name }} · {{ optional($submission->decided_at)?->format('j M Y, H:i') }}">{{ strtoupper($submission->decision) }}</span>
                                @if ($canManage)
                                <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" wire:click="decide({{ $submission->id }}, null)" aria-label="Lift the stamp on copy {{ $submission->id }}" title="Lift the stamp">↺</button>
                                @endif
                            @elseif ($canManage)
                                <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" style="color:var(--cb-stamp-green);" wire:click="decide({{ $submission->id }}, 'approved')">Approve</button>
                                <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" style="color:var(--cb-stamp-red);" wire:click="decide({{ $submission->id }}, 'rejected')">Reject</button>
                            @endif
                        </td>
                        @foreach ($shownFields as $field)
                            @php
                                $fileUrl = \App\Support\RespondentFiles::url($team, $form, $submission, $field);
                            @endphp
                            <td class="cb-fieldval" data-label="{{ $field->label }}">@if ($fileUrl)<a href="{{ $fileUrl }}">Download</a>@else{{ \App\Support\AnswerFormatter::format($submission->data[$field->id] ?? null) }}@endif</td>
                        @endforeach
                        <td class="cb-actcell"><button wire:click="viewSubmission({{ $submission->id }})" class="cb-btn cb-btn--quiet cb-btn--sm">Open the copy</button></td>
                    </tr>
                @empty
                    <tr><td colspan="20" class="cb-emptycell">No submissions yet — the first copy lands here the moment someone submits.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div style="margin-top:16px;">{{ $submissions->links() }}</div>

    <x-dialog-modal wire:model.live="showDetailModal">
        <x-slot name="title">
            @if ($activeSubmission)
                Copy FRM-{{ str_pad((string) $form->id, 3, '0', STR_PAD_LEFT) }}/{{ $activeSubmission->id }}
            @else
                Copy
            @endif
        </x-slot>

        <x-slot name="content">
            @if ($activeSubmission)
                @if ($activeChain)
                    @include('livewire.forms.partials.chain-detail', ['chain' => $activeChain, 'copy' => $activeSubmission])
                @else
                <div style="display:flex;align-items:center;gap:10px;margin:0 0 14px;flex-wrap:wrap;">
                    @if ($activeSubmission->decision)
                        <span class="cb-stamp @if ($activeSubmission->decision === 'approved') cb-stamp--ok @endif cb-stamp--landed">{{ strtoupper($activeSubmission->decision) }}</span>
                        <span class="cb-dim" style="font-size:12.5px;color:var(--cb-muted);">by {{ $activeSubmission->decider?->name ?? 'someone no longer on the team' }} · {{ optional($activeSubmission->decided_at)?->format('j M Y, H:i') }}</span>
                        @if ($canManage)
                        <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" wire:click="decide({{ $activeSubmission->id }}, null)">Lift the stamp</button>
                        @endif
                    @elseif ($canManage)
                        <button type="button" class="cb-btn cb-btn--sm" style="color:var(--cb-stamp-green);" wire:click="decide({{ $activeSubmission->id }}, 'approved')">Approve this copy</button>
                        <button type="button" class="cb-btn cb-btn--sm" style="color:var(--cb-stamp-red);" wire:click="decide({{ $activeSubmission->id }}, 'rejected')">Reject this copy</button>
                    @endif
                </div>
                @endif
            @endif
            <div style="display:grid;gap:12px;">
                @foreach ($activeRows as $row)
                    <div style="border:1px solid var(--cb-boxline);border-radius:2px;padding:10px 12px;position:relative;background:var(--cb-sheet);">
                        <p style="margin:0 0 3px;font-weight:600;font-size:13px;">{{ $row['label'] }}</p>
                        <p style="margin:0;color:var(--cb-ink);overflow-wrap:break-word;border-bottom:1px dotted var(--cb-boxline);padding-bottom:3px;">@if ($row['url'])<a href="{{ $row['url'] }}">{{ $row['value'] }} · download</a>@else{{ $row['value'] !== '' ? $row['value'] : '—' }}@endif</p>
                    </div>
                @endforeach
            </div>
        </x-slot>

        <x-slot name="footer">
            @if ($activeSubmission && $canManage)
                <div class="cb-modal-note">
                    <label class="cb-label" for="desk-note">Internal note (never shown to the respondent)</label>
                    <textarea id="desk-note" class="cb-textarea" rows="2" wire:model="noteDraft"></textarea>
                    @error('noteDraft')<p class="cb-error" role="alert">{{ $message }}</p>@enderror
                    <button wire:click="saveNote" class="cb-btn cb-btn--sm" style="margin-top:6px;">Save note</button>
                </div>
            @endif
            @if ($activeSubmission && $activeSubmission->user_id)
                <button wire:click="exportUserData({{ $activeSubmission->id }})" class="cb-btn cb-btn--quiet" style="margin-right:8px;">Export User Data</button>
            @endif
            <button wire:click="closeDetailModal" class="cb-btn">Close</button>
        </x-slot>
    </x-dialog-modal>
</div>
