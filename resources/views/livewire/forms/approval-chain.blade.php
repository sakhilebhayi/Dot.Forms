{{-- Approval chains A1: the chain editor. Steps are ordered with buttons, not dragging, so it works on a phone and by keyboard. --}}
<details @if ($steps !== []) open @endif>
    <summary>Approval</summary>
    <div>
        @if (session('approval-status'))
            <p class="cb-hint" role="status" style="color:var(--cb-ink);margin:0 0 10px;">{{ session('approval-status') }}</p>
        @endif

        @if ($steps === [])
            <p class="cb-hint" style="margin:0 0 10px;">One approve or reject stamp per copy, set by anyone who manages the copies. Add steps to have copies approved by named people, in order.</p>
        @else
            <p class="cb-hint" style="margin:0 0 10px;">Copies are approved step by step, in this order. Where a step names several people, any one of them may decide it. A rejection at any step stops the chain. Changes apply to copies that come in from now on.</p>
        @endif

        @if (collect($steps)->contains(fn ($step) => ($step['approver_ids'] ?? []) === []))
            <p class="cb-hint" role="status" style="color:var(--cb-ink);margin:0 0 10px;">Choose who approves each step, then save the chain. The form can't be published until every step names someone, or until you remove the chain.</p>
        @endif

        @error('steps')<p class="cb-error" role="alert">{{ $message }}</p>@enderror

        @if ($steps !== [])
            <ol class="ac-steps" role="list">
                @foreach ($steps as $i => $step)
                    @php $chosen = array_map('intval', (array) ($step['approver_ids'] ?? [])); @endphp
                    <li class="ac-step" wire:key="approval-step-{{ $i }}">
                        <div class="ac-step__head">
                            <span class="cb-serial ac-step__n" aria-hidden="true">{{ $i + 1 }}</span>
                            @if ($canChange)
                                <label class="sr-only" for="ac-label-{{ $i }}">Name of step {{ $i + 1 }}</label>
                                <input id="ac-label-{{ $i }}" type="text" maxlength="60" wire:model.blur="steps.{{ $i }}.label" class="cb-input" placeholder="e.g. Line manager" />
                            @else
                                <span class="ac-step__label">{{ $step['label'] }}</span>
                            @endif
                        </div>
                        @error("steps.$i.label")<p class="cb-error" role="alert">{{ $message }}</p>@enderror

                        <ul class="ac-people" role="list" aria-label="Who approves step {{ $i + 1 }}">
                            @forelse ($chosen as $id)
                                <li class="ac-person">
                                    <span>{{ $members[$id] ?? 'Someone no longer on the team' }}</span>
                                    @if ($canChange)
                                        <button type="button" class="ac-person__x" wire:click="removeApprover({{ $i }}, {{ $id }})" aria-label="Remove {{ $members[$id] ?? 'this person' }} from step {{ $i + 1 }}">×</button>
                                    @endif
                                </li>
                            @empty
                                <li class="cb-hint">Nobody yet.</li>
                            @endforelse
                        </ul>

                        @if ($canChange && count($chosen) < $maxApprovers)
                            @php $taken = collect($steps)->flatMap(fn ($st) => array_map('intval', (array) ($st['approver_ids'] ?? [])))->all(); $left = array_diff_key($members, array_flip($taken)); @endphp
                            @if ($left !== [])
                                <label class="sr-only" for="ac-add-{{ $i }}">Add someone to step {{ $i + 1 }}</label>
                                <select id="ac-add-{{ $i }}" class="cb-select" wire:change="addApprover({{ $i }}, $event.target.value)" wire:key="ac-add-{{ $i }}-{{ count($chosen) }}">
                                    <option value="">{{ $chosen === [] ? 'Choose who approves' : 'Add another approver' }}</option>
                                    @foreach ($left as $id => $name)
                                        <option value="{{ $id }}">{{ $name }}</option>
                                    @endforeach
                                </select>
                            @endif
                        @endif
                        @error("steps.$i.approver_ids")<p class="cb-error" role="alert">{{ $message }}</p>@enderror

                        @if ($canChange)
                            <div class="ac-step__tools">
                                <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" wire:click="moveStepUp({{ $i }})" @disabled($i === 0) aria-label="Move step {{ $i + 1 }} up">Up</button>
                                <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" wire:click="moveStepDown({{ $i }})" @disabled($i === count($steps) - 1) aria-label="Move step {{ $i + 1 }} down">Down</button>
                                <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" style="color:var(--cb-stamp-red);margin-left:auto;" wire:click="removeStep({{ $i }})" aria-label="Remove step {{ $i + 1 }}">Remove step</button>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif

        @if ($steps !== [])
            <label class="cb-check" style="margin:12px 0 0;">
                <input type="checkbox" wire:model="tellSender" @disabled(! $canChange) />
                <span>Email the person who sent a copy in when it is approved or rejected</span>
            </label>
            <p class="cb-hint" style="margin:4px 0 0;">Goes to their account's address, or the first email answer on the copy. It waits {{ \App\Notifications\ApprovalOutcomeNotification::UNDO_WINDOW_MINUTES }} minutes, so an undo stops it. A rejection's reason is included; the answers never are.</p>
        @endif

        @if ($canChange)
            <div class="ac-actions">
                @if (count($steps) < $maxSteps)
                    <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" wire:click="addStep">Add a step</button>
                @endif
                <button type="button" class="cb-btn cb-btn--sm" wire:click="save">Save the chain</button>
                @if ($steps !== [])
                    <button type="button" class="cb-btn cb-btn--quiet cb-btn--sm" wire:click="removeChain" wire:confirm="Remove the chain? Copies go back to the single approve or reject stamp.">Remove the chain</button>
                @endif
            </div>
        @else
            <p class="cb-hint" style="margin:10px 0 0;">Only the form's owner can change who approves.</p>
        @endif
    </div>
</details>
