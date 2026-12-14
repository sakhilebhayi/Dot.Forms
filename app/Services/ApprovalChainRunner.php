<?php

namespace App\Services;

use App\Models\Form;
use App\Models\FormApprovalStep;
use App\Models\FormAuditEvent;
use App\Models\FormSubmission;
use App\Models\SubmissionApproval;
use App\Models\User;
use App\Notifications\ApprovalOutcomeNotification;
use App\Notifications\ApprovalStepOpenedNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Approval chains A2 (docs/programme/APPROVAL_CHAINS_PLAN.md): runs a copy through the chain it came in under.
 *
 * Every rule is checked here, on the server, inside a transaction that locks the copy, so two people pressing at once
 * cannot both decide the same step:
 * - only the people named on the open step may decide it, and only while they are still on the form's team;
 * - nobody decides a copy they sent in themselves;
 * - one person decides one step of a copy;
 * - a rejection needs a reason and ends the chain; the last approval ends it too, and either sets the copy's stamp;
 * - the person who decided may undo it while the next step is still open;
 * - the form's owner may name new people for an open step (when an approver has left, for instance).
 */
final class ApprovalChainRunner
{
    /**
     * Copies the form's chain onto a new copy. A form without steps adds nothing: the copy keeps the single stamp.
     */
    public function start(FormSubmission $copy): void
    {
        if (SubmissionApproval::query()->where('form_submission_id', $copy->id)->exists()) {
            return;
        }

        $steps = FormApprovalStep::query()->where('form_id', $copy->form_id)->orderBy('position')->get();
        foreach ($steps as $step) {
            SubmissionApproval::query()->create([
                'form_submission_id' => $copy->id,
                'position' => $step->position,
                'label' => $step->label,
                'approver_ids' => array_map('intval', $step->approver_ids),
            ]);
        }
    }

    /** @return Collection<int, SubmissionApproval> the copy's steps, in order */
    public function steps(FormSubmission $copy): Collection
    {
        return SubmissionApproval::query()->where('form_submission_id', $copy->id)->orderBy('position')->get();
    }

    public function hasChain(FormSubmission $copy): bool
    {
        return SubmissionApproval::query()->where('form_submission_id', $copy->id)->exists();
    }

    /**
     * The step waiting for a decision: the first undecided one, unless an earlier step rejected the copy.
     *
     * @param  Collection<int, SubmissionApproval>|null  $steps
     */
    public function openStep(FormSubmission $copy, ?Collection $steps = null): ?SubmissionApproval
    {
        foreach ($steps ?? $this->steps($copy) as $step) {
            if ($step->decision === 'rejected') {
                return null;
            }
            if ($step->decision === null) {
                return $step;
            }
        }

        return null;
    }

    /**
     * True when nobody named on the open step is still on the form's team: it waits for the form's owner.
     */
    public function waitsForApprover(Form $form, SubmissionApproval $step): bool
    {
        return $this->currentApprovers($form, $step) === [];
    }

    /** @return list<int> the step's named people who are still members of the form's team */
    public function currentApprovers(Form $form, SubmissionApproval $step): array
    {
        $members = $form->team?->allUsers()->pluck('id')->map(fn ($id): int => (int) $id)->all() ?? [];

        return array_values(array_intersect(array_map('intval', $step->approver_ids), $members));
    }

    public function canDecide(Form $form, FormSubmission $copy, User $user): bool
    {
        $steps = $this->steps($copy);
        $open = $this->openStep($copy, $steps);

        return $open !== null && $this->refusal($form, $copy, $user, $open, $steps) === null;
    }

    /**
     * @throws AuthorizationException when the user may not decide the open step
     * @throws ValidationException when a rejection has no reason
     */
    public function decide(Form $form, FormSubmission $copy, User $user, string $decision, ?string $reason = null): void
    {
        abort_unless(in_array($decision, FormSubmission::DECISIONS, true), 422);
        $reason = trim((string) $reason);

        if ($decision === 'rejected' && mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['rejectReason' => 'Say why it is rejected, so the person who sent it knows what to change.']);
        }
        if (mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['rejectReason' => 'Keep the reason to 500 characters.']);
        }

        DB::transaction(function () use ($form, $copy, $user, $decision, $reason): void {
            $locked = $this->lock($copy);
            $steps = $this->steps($locked);
            $open = $this->openStep($locked, $steps);

            if ($open === null) {
                throw new AuthorizationException('Nothing is waiting for a decision on this copy.');
            }
            $refusal = $this->refusal($form, $locked, $user, $open, $steps);
            if ($refusal !== null) {
                throw new AuthorizationException($refusal);
            }

            $open->forceFill([
                'decision' => $decision,
                'reason' => $decision === 'rejected' ? $reason : null,
                'decided_by' => $user->id,
                'decided_at' => now(),
            ])->save();

            $last = (int) $steps->max('position') === (int) $open->position;
            if ($decision === 'rejected' || $last) {
                $locked->forceFill(['decision' => $decision, 'decided_by' => $user->id, 'decided_at' => now()])->save();
                $this->tellSender($form, $locked, $decision, $decision === 'rejected' ? $reason : null);
            } else {
                $this->announce($form, $locked);
            }

            FormAuditEvent::record((int) $form->team_id, (int) $form->id, 'approval.decided', [
                'submission_id' => $locked->id, 'position' => $open->position, 'decision' => $decision,
            ]);
        });
    }

    /**
     * The person who took the latest decision undoes it. Only the latest one: an earlier step is settled once the next
     * step has been decided. Undoing the final decision lifts the copy's stamp.
     *
     * @throws AuthorizationException
     */
    public function undo(Form $form, FormSubmission $copy, User $user): void
    {
        DB::transaction(function () use ($form, $copy, $user): void {
            $locked = $this->lock($copy);
            $latest = $this->steps($locked)->whereNotNull('decision')->sortByDesc('position')->first();

            if (! $latest instanceof SubmissionApproval || (int) $latest->decided_by !== (int) $user->id || ! $user->belongsToTeam($form->team)) {
                throw new AuthorizationException('Only the person who took the latest decision may undo it.');
            }

            $latest->forceFill(['decision' => null, 'reason' => null, 'decided_by' => null, 'decided_at' => null])->save();
            $locked->forceFill(['decision' => null, 'decided_by' => null, 'decided_at' => null])->save();

            FormAuditEvent::record((int) $form->team_id, (int) $form->id, 'approval.undone', [
                'submission_id' => $locked->id, 'position' => $latest->position,
            ]);
        });
    }

    /**
     * Names new people for the copy's open step. Only someone who may set the form's chain may do this.
     *
     * @param  list<int|string>  $userIds
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function replaceApprovers(Form $form, FormSubmission $copy, User $actor, array $userIds): void
    {
        if (! $form->canManageApprovalChainBy($actor)) {
            throw new AuthorizationException('Only the form\'s owner can change who approves.');
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn (int $id): bool => $id > 0)));

        DB::transaction(function () use ($form, $copy, $ids): void {
            $locked = $this->lock($copy);
            $steps = $this->steps($locked);
            $open = $this->openStep($locked, $steps);

            if ($open === null) {
                throw ValidationException::withMessages(['replaceApprovers' => 'Nothing is waiting for a decision on this copy.']);
            }

            $members = $form->team?->allUsers()->pluck('id')->map(fn ($id): int => (int) $id)->all() ?? [];
            $elsewhere = $steps->where('position', '!=', $open->position)
                ->flatMap(fn (SubmissionApproval $s): array => array_merge(array_map('intval', $s->approver_ids), $s->decided_by ? [(int) $s->decided_by] : []))
                ->all();

            $message = match (true) {
                $ids === [] => 'Choose who approves this step.',
                count($ids) > FormApprovalStep::MAX_APPROVERS => 'A step can name at most '.FormApprovalStep::MAX_APPROVERS.' people.',
                array_diff($ids, $members) !== [] => 'Choose people on this team.',
                array_intersect($ids, $elsewhere) !== [] => 'Someone you chose is on another step of this copy. A person approves one step only.',
                $locked->user_id !== null && in_array((int) $locked->user_id, $ids, true) => 'The person who sent this copy in cannot approve it.',
                default => null,
            };
            if ($message !== null) {
                throw ValidationException::withMessages(['replaceApprovers' => $message]);
            }

            $before = array_map('intval', $open->approver_ids);
            $open->forceFill(['approver_ids' => $ids])->save();
            $this->announce($form, $locked, array_values(array_diff($ids, $before)));

            FormAuditEvent::record((int) $form->team_id, (int) $form->id, 'approval.reassigned', [
                'submission_id' => $locked->id, 'position' => $open->position, 'from' => $before, 'to' => $ids,
            ]);
        });
    }

    /**
     * Copies whose open step names this person: the desk's "Waiting for me".
     *
     * @param  Builder<FormSubmission>  $query
     * @return Builder<FormSubmission>
     */
    public function scopeWaitingFor(Builder $query, User $user): Builder
    {
        return $query->whereExists(function ($open) use ($user): void {
            $open->selectRaw('1')->from('submission_approvals as open_step')
                ->whereColumn('open_step.form_submission_id', 'form_submissions.id')
                ->whereNull('open_step.decision')
                ->whereJsonContains('open_step.approver_ids', (int) $user->id)
                ->whereNotExists(function ($earlier): void {
                    $earlier->selectRaw('1')->from('submission_approvals as earlier')
                        ->whereColumn('earlier.form_submission_id', 'open_step.form_submission_id')
                        ->whereColumn('earlier.position', '<', 'open_step.position')
                        ->where(fn ($q) => $q->whereNull('earlier.decision')->orWhere('earlier.decision', 'rejected'));
                });
        })->where(fn ($q) => $q->whereNull('form_submissions.user_id')->orWhere('form_submissions.user_id', '!=', $user->id));
    }

    /**
     * Tells the open step's people that a copy waits for them (A3). Only people still on the team, never the sender, and,
     * when $only is given, only those (people newly named on the step). Notifications go after the transaction commits.
     *
     * @param  list<int>|null  $only
     */
    public function announce(Form $form, FormSubmission $copy, ?array $only = null): void
    {
        $open = $this->openStep($copy);
        if ($open === null) {
            return;
        }

        $ids = array_values(array_filter(
            $this->currentApprovers($form, $open),
            fn (int $id): bool => ($only === null || in_array($id, $only, true)) && $id !== (int) $copy->user_id,
        ));
        if ($ids === []) {
            return;
        }

        Notification::send(User::query()->whereIn('id', $ids)->get(), new ApprovalStepOpenedNotification($form, $copy, $open));
    }

    /**
     * Where the form turns it on, tells the person who sent the copy how the chain ended (A3, decision 3): their account's
     * address when they were signed in, otherwise the first email answer on the copy. No address, no email.
     */
    public function tellSender(Form $form, FormSubmission $copy, string $decision, ?string $reason = null): void
    {
        if (! (bool) data_get($form->settings, 'approval_outcome_email', false)) {
            return;
        }

        $address = $this->senderAddress($form, $copy);
        if ($address === null) {
            return;
        }

        Notification::route('mail', $address)->notify(new ApprovalOutcomeNotification($form, $copy, $decision, $reason));
    }

    private function senderAddress(Form $form, FormSubmission $copy): ?string
    {
        $candidates = [];
        if ($copy->user_id !== null) {
            $candidates[] = User::query()->whereKey($copy->user_id)->value('email');
        }
        $data = (array) $copy->data;
        foreach ($form->fields()->where('type', 'email')->orderBy('order')->pluck('id') as $fieldId) {
            $candidates[] = $data[(string) $fieldId] ?? $data[(int) $fieldId] ?? null;
        }

        foreach ($candidates as $candidate) {
            $candidate = is_string($candidate) ? trim($candidate) : '';
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Why this user may not decide the open step, or null when they may.
     *
     * @param  Collection<int, SubmissionApproval>  $steps
     */
    private function refusal(Form $form, FormSubmission $copy, User $user, SubmissionApproval $open, Collection $steps): ?string
    {
        if (! $form->team || ! $user->belongsToTeam($form->team) || ! $form->canViewSubmissionsBy($user)) {
            return 'Only people on this team can decide.';
        }
        if (! in_array((int) $user->id, array_map('intval', $open->approver_ids), true)) {
            return 'This step waits for someone else.';
        }
        if ($copy->user_id !== null && (int) $copy->user_id === (int) $user->id) {
            return 'Nobody approves a copy they sent in themselves.';
        }
        if ($steps->contains(fn (SubmissionApproval $s): bool => (int) $s->decided_by === (int) $user->id)) {
            return 'You have already decided a step of this copy. A person approves one step only.';
        }

        return null;
    }

    private function lock(FormSubmission $copy): FormSubmission
    {
        /** @var FormSubmission $locked */
        $locked = FormSubmission::query()->whereKey($copy->id)->lockForUpdate()->firstOrFail();

        return $locked;
    }
}
