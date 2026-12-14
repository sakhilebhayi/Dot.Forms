{{-- Approval chains A2: the open copy's chain, step by step, with what this person may do. --}}
@php $open = $chain['open']; @endphp
<section class="ac-detail" aria-labelledby="ac-detail-h">
    <h3 id="ac-detail-h" class="cb-label" style="margin:0 0 8px;">Approval</h3>
    @if ($copy->decision)
        <p style="margin:0 0 10px;"><span class="cb-stamp @if ($copy->decision === 'approved') cb-stamp--ok @endif cb-stamp--landed">{{ strtoupper($copy->decision) }}</span></p>
    @endif
    <ol class="ac-trail" role="list">
        @foreach ($chain['steps'] as $step)
            <li class="ac-trail__step @if ($open && $step->position === $open->position) ac-trail__step--open @endif">
                <span class="cb-serial">{{ $step->position }}</span>
                <div>
                    <p class="ac-trail__label">{{ $step->label }}</p>
                    <p class="cb-hint" style="margin:0;">
                        @if ($step->decision === 'approved')
                            Approved by {{ $assignees[$step->decided_by] ?? 'someone no longer on the team' }} · {{ optional($step->decided_at)?->format('j M Y, H:i') }}
                        @elseif ($step->decision === 'rejected')
                            Rejected by {{ $assignees[$step->decided_by] ?? 'someone no longer on the team' }} · {{ optional($step->decided_at)?->format('j M Y, H:i') }}
                        @elseif ($open && $step->position === $open->position)
                            Waiting for {{ collect($step->approver_ids)->map(fn ($id) => $assignees[(int) $id] ?? null)->filter()->join(', ', ' or ') ?: 'an approver' }}
                        @elseif ($copy->decision === 'rejected')
                            Not reached: the chain stopped at a rejection
                        @else
                            Not yet · {{ collect($step->approver_ids)->map(fn ($id) => $assignees[(int) $id] ?? null)->filter()->join(', ', ' or ') }}
                        @endif
                    </p>
                    @if ($step->decision === 'rejected' && $step->reason)
                        <p class="ac-trail__reason">“{{ $step->reason }}”</p>
                    @endif
                </div>
            </li>
        @endforeach
    </ol>

    @if ($chain['canDecide'])
        <div class="ac-decide">
            <button type="button" class="cb-btn cb-btn--sm" style="color:var(--cb-stamp-green);" wire:click="approveStep({{ $copy->id }})">Approve: {{ $open->label }}</button>
            <label class="cb-label" for="ac-reason" style="margin-top:10px;">Reason for rejecting</label>
            <textarea id="ac-reason" class="cb-textarea" rows="2" maxlength="500" wire:model="rejectReason" placeholder="What should change, so it can be sent again"></textarea>
            @error('rejectReason')<p class="cb-error" role="alert">{{ $message }}</p>@enderror
            <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" style="color:var(--cb-stamp-red);margin-top:6px;" wire:click="rejectStep({{ $copy->id }})">Reject</button>
        </div>
    @endif

    @if ($chain['canUndo'])
        <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" style="margin-top:8px;" wire:click="undoStep({{ $copy->id }})" wire:confirm="Undo your decision? The step opens again.">Undo my decision</button>
    @endif

    @if ($chain['waitsForApprover'])
        <p class="cb-hint" role="status" style="margin:10px 0 0;">Nobody named on this step is still on the team, so the copy waits for an approver.</p>
        @if ($chain['canReplace'])
            <label class="cb-label" for="ac-replace" style="margin-top:8px;">Choose who approves {{ $open->label }}</label>
            <select id="ac-replace" class="cb-select" wire:change="replaceStepApprovers({{ $copy->id }}, [$event.target.value])">
                <option value="">Choose someone on the team</option>
                @foreach ($assignees as $id => $name)
                    @continue(in_array((int) $id, $chain['replaceBlocked'], true))
                    <option value="{{ $id }}">{{ $name }}</option>
                @endforeach
            </select>
            <p class="cb-hint" style="margin:4px 0 0;">People on another step of this copy aren't listed: a person approves one step only.</p>
            @error('replaceApprovers')<p class="cb-error" role="alert">{{ $message }}</p>@enderror
        @endif
    @endif
</section>
