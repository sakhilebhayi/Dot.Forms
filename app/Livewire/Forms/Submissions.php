<?php

namespace App\Livewire\Forms;

use App\Jobs\BuildSubmissionsExportJob;
use App\Models\Form;
use App\Models\FormAuditEvent;
use App\Models\FormExport;
use App\Models\FormSubmission;
use App\Models\SubmissionApproval;
use App\Models\Team;
use App\Models\User;
use App\Services\ApprovalChainRunner;
use App\Support\AnswerFormatter;
use App\Support\AnswerSearch;
use App\Support\FieldTypes;
use App\Support\RespondentFiles;
use App\Support\Retention;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.app')]
class Submissions extends Component
{
    use WithPagination;

    #[Locked]
    public Team $team;

    #[Locked]
    public Form $form;

    /**
     * @var array<int, int>
     */
    public array $selectedFieldIds = [];

    /**
     * @var array<int, int>
     */
    public array $selectedSubmissionIds = [];

    #[Url(as: 'q')]
    public string $search = '';

    /** EA-4 (E-05): the copy a notification links to opens straight away. */
    #[Url(as: 'copy')]
    public ?int $openCopy = null;

    public bool $showDetailModal = false;

    #[Locked]
    public ?FormSubmission $activeSubmission = null;

    /** The desk (R-30 Phase 4): filter by working state; edit note on the open copy. */
    #[Url(as: 'show', except: 'all')]
    public string $statusFilter = 'all';

    public string $noteDraft = '';

    /** Approval chains A2: the reason typed before rejecting a step. */
    public string $rejectReason = '';

    public function setStatus(int $submissionId, string $status): void
    {
        $this->authorizeManage();

        if (! in_array($status, FormSubmission::STATUSES, true)) {
            return;
        }

        $this->form->submissions()->whereKey($submissionId)->update(['status' => $status]);

        if ($this->activeSubmission?->id === $submissionId) {
            $this->activeSubmission->refresh();
        }
    }

    /**
     * The approval stamp (R-30 leftovers): APPROVED or REJECTED on a copy, with who
     * decided and when; null lifts the stamp. One decision per copy — a chain of
     * stages is not built and not claimed.
     */
    public function decide(int $submissionId, ?string $decision): void
    {
        $this->authorizeManage();

        // A copy with an approval chain is decided step by step (approveStep, rejectStep), never by the single stamp.
        abort_if(app(ApprovalChainRunner::class)->hasChain($this->form->submissions()->findOrFail($submissionId)), 403);

        if ($decision !== null && ! in_array($decision, FormSubmission::DECISIONS, true)) {
            return;
        }

        FormAuditEvent::record((int) $this->team->id, (int) $this->form->id, 'copy.decided', ['submission_id' => $submissionId, 'decision' => $decision]);

        $this->form->submissions()->whereKey($submissionId)->update([
            'decision' => $decision,
            'decided_by' => $decision === null ? null : Auth::id(),
            'decided_at' => $decision === null ? null : now(),
        ]);

        if ($this->activeSubmission?->id === $submissionId) {
            $this->activeSubmission->refresh();
        }
    }

    /** Approval chains A2: the open step's approver approves. Every rule is checked in ApprovalChainRunner. */
    public function approveStep(int $submissionId): void
    {
        $this->authorizeView();

        app(ApprovalChainRunner::class)->decide($this->form, $this->form->submissions()->findOrFail($submissionId), $this->user(), 'approved');
        $this->afterChainChange($submissionId, 'Approved. The copy moves to the next step, or is stamped APPROVED if this was the last.');
    }

    public function rejectStep(int $submissionId): void
    {
        $this->authorizeView();

        app(ApprovalChainRunner::class)->decide($this->form, $this->form->submissions()->findOrFail($submissionId), $this->user(), 'rejected', $this->rejectReason);
        $this->rejectReason = '';
        $this->afterChainChange($submissionId, 'Rejected. The chain stops here and the copy is stamped REJECTED.');
    }

    public function undoStep(int $submissionId): void
    {
        $this->authorizeView();

        app(ApprovalChainRunner::class)->undo($this->form, $this->form->submissions()->findOrFail($submissionId), $this->user());
        $this->afterChainChange($submissionId, 'Your decision is undone. The step is open again.');
    }

    /** @param list<int|string> $userIds */
    public function replaceStepApprovers(int $submissionId, array $userIds): void
    {
        $this->authorizeView();

        app(ApprovalChainRunner::class)->replaceApprovers($this->form, $this->form->submissions()->findOrFail($submissionId), $this->user(), $userIds);
        $this->afterChainChange($submissionId, 'The open step has new approvers.');
    }

    /**
     * What the desk shows for a copy's chain: its steps, the open one, and what this person may do. Null: no chain.
     *
     * @return array{steps: Collection<int, SubmissionApproval>, open: ?SubmissionApproval, canDecide: bool, canUndo: bool, waitsForApprover: bool, canReplace: bool, replaceBlocked: list<int>}|null
     */
    private function chainView(FormSubmission $copy): ?array
    {
        $steps = $copy->approvals;
        if ($steps->isEmpty()) {
            return null;
        }

        $runner = app(ApprovalChainRunner::class);
        $user = $this->user();
        $open = $runner->openStep($copy, $steps);
        $latest = $steps->whereNotNull('decision')->sortByDesc('position')->first();

        return [
            'steps' => $steps,
            'open' => $open,
            'canDecide' => $open !== null && $runner->canDecide($this->form, $copy, $user),
            'canUndo' => $latest !== null && (int) $latest->decided_by === (int) $user->id,
            'waitsForApprover' => $open !== null && $runner->waitsForApprover($this->form, $open),
            'canReplace' => $open !== null && $this->form->canManageApprovalChainBy($user),
            // People the runner would refuse for the open step: anyone on or deciding another step, and the sender (A5 walk).
            'replaceBlocked' => $open === null ? [] : $steps->where('position', '!=', $open->position)
                ->flatMap(fn (SubmissionApproval $s): array => array_merge(array_map('intval', $s->approver_ids), $s->decided_by ? [(int) $s->decided_by] : []))
                ->push((int) $copy->user_id)->filter()->unique()->values()->all(),
        ];
    }

    private function afterChainChange(int $submissionId, string $message): void
    {
        if ($this->activeSubmission?->id === $submissionId) {
            $this->activeSubmission->refresh();
        }
        session()->flash('status', $message);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    public function assign(int $submissionId, ?int $userId): void
    {
        $this->authorizeManage();

        // Only someone on this team may hold a copy.
        if ($userId !== null && ! $this->team->users->contains('id', $userId) && $this->team->user_id !== $userId) {
            return;
        }

        $this->form->submissions()->whereKey($submissionId)->update(['assigned_to' => $userId ?: null]);

        if ($this->activeSubmission?->id === $submissionId) {
            $this->activeSubmission->refresh();
        }
    }

    public function saveNote(): void
    {
        $this->authorizeManage();

        if (! $this->activeSubmission) {
            return;
        }

        $this->validate(['noteDraft' => ['nullable', 'string', 'max:5000']]);

        $this->form->submissions()->whereKey($this->activeSubmission->id)
            ->update(['internal_note' => $this->noteDraft ?: null]);
        $this->activeSubmission->refresh();

        session()->flash('status', 'Note saved on copy FRM-'.str_pad((string) $this->form->id, 3, '0', STR_PAD_LEFT).'/'.$this->activeSubmission->id.'. Respondents never see it.');
    }

    /** @return array<int, string> id => name, the people a copy can be assigned to */
    protected function assignees(): array
    {
        return $this->team->allUsers()->pluck('name', 'id')->all();
    }

    public function mount(Team $team, Form $form): void
    {
        $this->team = $team;
        $this->form = $form;
        $this->authorizeView();

        Retention::apply($this->form);

        $this->form->load('fields');
        $this->selectedFieldIds = $this->collectableFields()->pluck('id')->all();

        if ($this->openCopy !== null && $this->form->submissions()->whereKey($this->openCopy)->exists()) {
            $this->viewSubmission($this->openCopy);
        }
    }

    /**
     * EA-1 (S-05): every later request re-checks access. A Livewire snapshot never
     * expires, so a member removed from the company must not keep reading or acting
     * through a page they opened before.
     */
    public function hydrate(): void
    {
        $this->authorizeView();
    }

    /** Read access to this form's copies, from fresh database state. */
    protected function authorizeView(): void
    {
        $user = Auth::user();

        abort_unless($user !== null, 403);
        Gate::forUser($user)->authorize('view', $this->team);
        $this->form->assertBelongsToTeam($this->team);

        abort_unless($this->form->canViewSubmissionsBy($user), 403);
    }

    /** Changing copies is for admins, editors and form owners/editors; viewers read only (S-04). */
    protected function authorizeManage(): void
    {
        $this->authorizeView();

        abort_unless($this->form->canManageSubmissionsBy(Auth::user()), 403);
    }

    protected function canManage(): bool
    {
        $user = Auth::user();

        return $user !== null && $this->form->canManageSubmissionsBy($user);
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatedSelectedFieldIds(): void
    {
        $this->selectedFieldIds = array_values(array_map('intval', $this->selectedFieldIds));
    }

    public function viewSubmission(int $submissionId): void
    {
        $this->activeSubmission = $this->form->submissions()->findOrFail($submissionId);
        $this->noteDraft = (string) ($this->activeSubmission->internal_note ?? '');
        $this->showDetailModal = true;
    }

    public function closeDetailModal(): void
    {
        $this->showDetailModal = false;
        $this->activeSubmission = null;
    }

    public function deleteSelected(): void
    {
        $this->authorizeManage();

        $ids = array_values(array_unique(array_map('intval', $this->selectedSubmissionIds)));

        if ($ids === []) {
            return;
        }

        // One by one, so each copy's files go too (EA-3, D-02); recorded (D-06).
        $deleted = $this->form->submissions()->whereIn('id', $ids)->get()->each->delete()->count();
        FormAuditEvent::record((int) $this->team->id, (int) $this->form->id, 'copies.deleted', ['count' => $deleted]);
        $this->selectedSubmissionIds = [];

        session()->flash('status', 'Selected submissions deleted.');
    }

    /** EA-6 (P-02): an export is built on the queue and offered below when it is ready. */
    public function exportCsv(): void
    {
        $this->queueExport('csv');
    }

    public function exportExcel(): void
    {
        $this->authorizeView();

        if (! extension_loaded('zip')) {
            session()->flash('status', 'XLSX export requires the PHP zip extension. Exporting CSV instead.');
            $this->queueExport('csv');

            return;
        }

        if ($this->form->submissions()->count() > (int) config('dotforms.exports.xlsx_max_rows', 20000)) {
            session()->flash('status', 'There are too many copies for an Excel file. Exporting CSV instead, which opens in Excel too.');
            $this->queueExport('csv');

            return;
        }

        $this->queueExport('xlsx');
    }

    protected function queueExport(string $format): void
    {
        $this->authorizeView();
        FormExport::prune();

        $waiting = FormExport::query()
            ->where('form_id', $this->form->id)
            ->where('user_id', Auth::id())
            ->where('status', FormExport::PENDING)
            ->count();

        if ($waiting >= FormExport::MAX_PENDING) {
            session()->flash('status', 'You already have exports being prepared for this form. Wait for one to finish.');

            return;
        }

        $export = FormExport::query()->create([
            'team_id' => $this->team->id,
            'form_id' => $this->form->id,
            'user_id' => Auth::id(),
            'format' => $format,
            'field_ids' => $this->effectiveFieldIds(),
            'status' => FormExport::PENDING,
        ]);

        FormAuditEvent::record((int) $this->team->id, (int) $this->form->id, 'copies.exported', ['format' => $format, 'export' => $export->id]);
        BuildSubmissionsExportJob::dispatch($export->id);

        session()->flash('status', 'Your export is being prepared. It appears below, with a download link, when it is ready.');
        $this->dispatch('export-requested');
    }

    public function exportUserData(int $submissionId)
    {
        $this->authorizeView();

        $submission = $this->form->submissions()->findOrFail($submissionId);

        if (! $submission->user_id) {
            session()->flash('status', 'This submission is anonymous, so there is no user profile data to export.');

            return null;
        }

        $userSubmissions = $this->form
            ->submissions()
            ->where('user_id', $submission->user_id)
            ->get(['id', 'submitted_at', 'data', 'ip_address', 'user_agent', 'completion_seconds'])
            ->map(fn ($item) => [
                'id' => $item->id,
                'submitted_at' => optional($item->submitted_at)?->toIso8601String(),
                'completion_seconds' => $item->completion_seconds,
                'data' => $item->data,
            ])
            ->all();

        $payload = [
            'form' => [
                'id' => $this->form->id,
                'title' => $this->form->title,
            ],
            'user_id' => $submission->user_id,
            'submissions' => $userSubmissions,
        ];

        return response()->streamDownload(function () use ($payload): void {
            echo json_encode($payload, JSON_PRETTY_PRINT);
        }, 'form-'.$this->form->id.'-user-'.$submission->user_id.'-data.json', [
            'Content-Type' => 'application/json',
        ]);
    }

    /**
     * @return array<int, int>
     */
    protected function effectiveFieldIds(): array
    {
        if ($this->selectedFieldIds === []) {
            return $this->collectableFields()->pluck('id')->all();
        }

        return $this->selectedFieldIds;
    }

    /** The fields that can hold an answer: structural page breaks never show as columns. */
    protected function collectableFields()
    {
        return $this->form->fields->filter(fn ($field) => FieldTypes::collectsAnswer($field->type))->values();
    }

    /**
     * @return array<int, array{label: string, value: string, url: string|null}>
     */
    protected function activeSubmissionRows(): array
    {
        if (! $this->activeSubmission) {
            return [];
        }

        $rows = [];

        foreach ($this->collectableFields() as $field) {
            $value = $this->activeSubmission->data[$field->id] ?? null;
            $url = RespondentFiles::url($this->team, $this->form, $this->activeSubmission, $field);
            $rows[] = [
                'label' => $field->label,
                'value' => $url !== null ? 'File received' : AnswerFormatter::format($value),
                'url' => $url,
            ];
        }

        if ($this->activeSubmission->consent_at) {
            $rows[] = [
                'label' => 'Consent',
                'value' => 'Given '.$this->activeSubmission->consent_at->toDateTimeString().' to: “'.$this->activeSubmission->consent_text.'”',
                'url' => null,
            ];
        }
        $rows[] = ['label' => 'Submitted At', 'value' => optional($this->activeSubmission->submitted_at)?->toDateTimeString() ?? '', 'url' => null];
        $rows[] = ['label' => 'IP Address', 'value' => (string) ($this->activeSubmission->ip_address ?? ''), 'url' => null];
        $rows[] = ['label' => 'User Agent', 'value' => (string) ($this->activeSubmission->user_agent ?? ''), 'url' => null];

        return $rows;
    }

    protected function submissions(): LengthAwarePaginator
    {
        return $this->form
            ->submissions()
            ->with('assignee', 'decider', 'approvals')
            ->when($this->search !== '', fn ($query) => AnswerSearch::apply($query, $this->search))
            ->when($this->statusFilter === 'mine', fn ($query) => app(ApprovalChainRunner::class)->scopeWaitingFor($query, $this->user()))
            ->when(! in_array($this->statusFilter, ['all', 'mine'], true), fn ($query) => $query->where('status', $this->statusFilter))
            ->latest('submitted_at')
            ->latest('id')
            ->paginate(15);
    }

    public function render()
    {
        $fields = $this->collectableFields();

        $submissions = $this->submissions();

        return view('livewire.forms.submissions', [
            'submissions' => $submissions,
            'chains' => collect($submissions->items())->mapWithKeys(fn (FormSubmission $copy): array => [$copy->id => $this->chainView($copy)])->all(),
            'activeChain' => $this->activeSubmission ? $this->chainView($this->activeSubmission->load('approvals')) : null,
            'fields' => $fields,
            'shownFields' => $fields->whereIn('id', $this->selectedFieldIds)->values(),
            'assignees' => $this->assignees(),
            'activeRows' => $this->activeSubmissionRows(),
            'canManage' => $this->canManage(),
        ]);
    }
}
