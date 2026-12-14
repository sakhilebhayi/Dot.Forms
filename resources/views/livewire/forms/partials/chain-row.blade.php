{{-- Approval chains A2: a copy's chain in its desk row. The stamp once the chain has ended; otherwise the open step. --}}
@php $open = $chain['open']; @endphp
@if ($submission->decision)
    <span class="cb-stamp @if ($submission->decision === 'approved') cb-stamp--ok @endif cb-stamp--landed" title="{{ $submission->decider?->name }} · {{ optional($submission->decided_at)?->format('j M Y, H:i') }}">{{ strtoupper($submission->decision) }}</span>
@elseif ($open)
    <span class="ac-row">
        <span class="ac-row__steps" aria-label="Approval: step {{ $open->position }} of {{ $chain['steps']->count() }}">
            @foreach ($chain['steps'] as $step)
                <span class="ac-dot @if ($step->decision === 'approved') ac-dot--done @elseif ($step->position === $open->position) ac-dot--open @endif" aria-hidden="true"></span>
            @endforeach
        </span>
        <span class="ac-row__label">{{ $chain['waitsForApprover'] ? $open->label.' waits for an approver' : 'Waiting: '.$open->label }}</span>
    </span>
    @if ($chain['canDecide'])
        <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" style="color:var(--cb-stamp-green);" wire:click="approveStep({{ $submission->id }})">Approve</button>
        <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" style="color:var(--cb-stamp-red);" wire:click="viewSubmission({{ $submission->id }})" aria-label="Reject copy {{ $submission->id }}: opens the copy to give a reason">Reject…</button>
    @endif
@endif
