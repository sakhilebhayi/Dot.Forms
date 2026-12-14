<?php

namespace App\Livewire\Forms;

use App\Models\Form;
use App\Models\FormApprovalStep;
use App\Models\FormAuditEvent;
use App\Models\Team;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Approval chains A1 (docs/programme/APPROVAL_CHAINS_PLAN.md): the chain editor in the builder's settings.
 *
 * A form with no steps keeps the single stamp. With steps, each copy will be decided step by step in order (A2). Only
 * the people who may hand out form roles may set the chain; anyone who may edit the form sees it read-only. Approvers
 * are named members of the form's team, at most five a step, and a person sits on one step only, so one person can never
 * clear a chain alone.
 */
class ApprovalChain extends Component
{
    #[Locked]
    public Team $team;

    #[Locked]
    public Form $form;

    /**
     * The steps as the page holds them. They come back from the browser, so save() reads them defensively.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $steps = [];

    /** A3: email the person who sent a copy in when its chain ends (decision 3: off unless the form turns it on). */
    public bool $tellSender = false;

    public function mount(Team $team, Form $form): void
    {
        $this->team = $team;
        $this->form = $form;
        $this->guard();

        $this->steps = $form->approvalSteps()->get()
            ->map(fn (FormApprovalStep $step): array => ['label' => $step->label, 'approver_ids' => array_map('intval', $step->approver_ids)])
            ->values()->all();
        $this->tellSender = (bool) data_get($form->settings, 'approval_outcome_email', false);
    }

    /**
     * Every request re-checks the right to see this form, from fresh database state: a Livewire snapshot never expires.
     */
    public function hydrate(): void
    {
        $this->guard();
    }

    public function addStep(): void
    {
        $this->authorizeChange();

        if (count($this->steps) >= FormApprovalStep::MAX_STEPS) {
            return;
        }

        $this->steps[] = ['label' => '', 'approver_ids' => []];
    }

    public function removeStep(int $index): void
    {
        $this->authorizeChange();

        unset($this->steps[$index]);
        $this->steps = array_values($this->steps);
    }

    public function moveStepUp(int $index): void
    {
        $this->authorizeChange();

        if ($index > 0 && isset($this->steps[$index])) {
            [$this->steps[$index - 1], $this->steps[$index]] = [$this->steps[$index], $this->steps[$index - 1]];
        }
    }

    public function moveStepDown(int $index): void
    {
        $this->authorizeChange();

        if (isset($this->steps[$index], $this->steps[$index + 1])) {
            [$this->steps[$index + 1], $this->steps[$index]] = [$this->steps[$index], $this->steps[$index + 1]];
        }
    }

    public function addApprover(int $index, int|string $userId): void
    {
        $this->authorizeChange();

        $userId = (int) $userId;
        if (! isset($this->steps[$index]) || $userId <= 0 || in_array($userId, $this->ids($index), true)) {
            return;
        }

        $this->steps[$index]['approver_ids'][] = $userId;
    }

    public function removeApprover(int $index, int $userId): void
    {
        $this->authorizeChange();

        if (isset($this->steps[$index])) {
            $this->steps[$index]['approver_ids'] = array_values(array_filter($this->ids($index), fn (int $id): bool => $id !== $userId));
        }
    }

    public function save(): void
    {
        $this->authorizeChange();

        $this->steps = array_map(fn (array $step, int $i): array => [
            'label' => trim((string) ($step['label'] ?? '')),
            'approver_ids' => $this->ids($i),
        ], $this->steps, array_keys($this->steps));

        $this->validateChain();

        DB::transaction(function (): void {
            // Read the settings fresh, so this never writes back a stale copy of what the builder saved meanwhile.
            $form = Form::withoutTeamScope()->whereKey($this->form->id)->lockForUpdate()->firstOrFail();
            $settings = (array) $form->settings;
            $settings['approval_outcome_email'] = $this->steps !== [] && $this->tellSender;
            $form->forceFill(['settings' => $settings])->save();

            $this->form->approvalSteps()->delete();
            foreach ($this->steps as $i => $step) {
                $this->form->approvalSteps()->create(['position' => $i + 1, 'label' => $step['label'], 'approver_ids' => $step['approver_ids']]);
            }
        });

        if ($this->steps === []) {
            FormAuditEvent::record((int) $this->team->id, (int) $this->form->id, 'approval.chain_removed');
            session()->flash('approval-status', 'No approval chain: copies keep the single approve or reject stamp.');

            return;
        }

        FormAuditEvent::record((int) $this->team->id, (int) $this->form->id, 'approval.chain_saved', [
            'outcome_email' => $this->tellSender,
            'steps' => array_map(fn (array $step): array => ['label' => $step['label'], 'approver_ids' => $step['approver_ids']], $this->steps),
        ]);

        $n = count($this->steps);
        session()->flash('approval-status', 'Approval chain saved: '.$n.' '.($n === 1 ? 'step' : 'steps').'.');
    }

    public function removeChain(): void
    {
        $this->authorizeChange();

        $this->steps = [];
        $this->save();
    }

    public function render(): View
    {
        $user = Auth::user();
        $members = $this->team->allUsers()->sortBy('name')->values();

        return view('livewire.forms.approval-chain', [
            'canChange' => $user instanceof User && $this->form->canManageApprovalChainBy($user),
            'members' => $members->mapWithKeys(fn (User $m): array => [(int) $m->id => (string) $m->name])->all(),
            'maxSteps' => FormApprovalStep::MAX_STEPS,
            'maxApprovers' => FormApprovalStep::MAX_APPROVERS,
        ]);
    }

    /**
     * Same gate as the builder: a member of the form's team who may edit forms or this form.
     */
    private function guard(): void
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);
        Gate::forUser($user)->authorize('view', $this->team);
        $this->form->assertBelongsToTeam($this->team);
        abort_unless(Gate::forUser($user)->allows('canEditForm', $this->team) || $this->form->editableBy($user), 403);
    }

    private function authorizeChange(): void
    {
        $user = Auth::user();

        abort_unless($user instanceof User && $this->form->canManageApprovalChainBy($user), 403);
    }

    /** @return list<int> the step's approvers as ids, without repeats */
    private function ids(int $index): array
    {
        $ids = array_map('intval', (array) ($this->steps[$index]['approver_ids'] ?? []));

        return array_values(array_unique(array_filter($ids, fn (int $id): bool => $id > 0)));
    }

    /**
     * @throws ValidationException
     */
    private function validateChain(): void
    {
        $memberIds = $this->team->allUsers()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $errors = [];
        $seen = [];

        if (count($this->steps) > FormApprovalStep::MAX_STEPS) {
            $errors['steps'] = 'A chain has at most '.FormApprovalStep::MAX_STEPS.' steps.';
        }

        foreach ($this->steps as $i => $step) {
            $n = $i + 1;

            if ($step['label'] === '') {
                $errors["steps.$i.label"] = "Give step $n a name, such as Line manager.";
            } elseif (mb_strlen($step['label']) > 60) {
                $errors["steps.$i.label"] = "Keep step $n's name to 60 characters.";
            }

            $ids = $step['approver_ids'];
            if ($ids === []) {
                $errors["steps.$i.approver_ids"] = "Choose who approves step $n.";
            } elseif (count($ids) > FormApprovalStep::MAX_APPROVERS) {
                $errors["steps.$i.approver_ids"] = "Step $n can name at most ".FormApprovalStep::MAX_APPROVERS.' people.';
            } elseif (array_diff($ids, $memberIds) !== []) {
                $errors["steps.$i.approver_ids"] = "Step $n names someone who is not on this team.";
            } elseif (array_intersect($ids, $seen) !== []) {
                $errors["steps.$i.approver_ids"] = "Someone on step $n is already on an earlier step. A person approves one step only.";
            }

            $seen = array_merge($seen, $ids);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
