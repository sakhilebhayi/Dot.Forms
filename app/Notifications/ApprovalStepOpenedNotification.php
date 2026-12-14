<?php

namespace App\Notifications;

use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\SubmissionApproval;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * Approval chains A3: "a copy waits for your approval", to the people named on the step that just opened. By email and in
 * the in-app list; someone who stopped emails for this form still gets the in-app note, because the copy cannot move without
 * them. Carries no answers: the form, the copy number, the step and a link to the desk, where access is checked.
 */
class ApprovalStepOpenedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(
        protected Form $form,
        protected FormSubmission $submission,
        protected SubmissionApproval $step,
    ) {
        $this->afterCommit();
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        $muted = DB::table('form_notification_mutes')->where('form_id', $this->form->id)->where('user_id', $notifiable->getKey())->exists();

        return $muted ? ['database'] : ['mail', 'database'];
    }

    /** @return array<string, string> */
    public function viaQueues(): array
    {
        $queue = (string) config('dotforms.queues.notifications', 'notifications');

        return ['mail' => $queue, 'database' => $queue];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mute = URL::signedRoute('forms.notifications.mute', ['form' => $this->form->id, 'user' => $notifiable->getKey()]);

        return (new MailMessage)
            ->subject('Waiting for your approval: '.$this->step->label.', '.$this->form->title.' ('.$this->serial().')')
            ->greeting('A copy waits for your approval')
            ->line('Form: '.$this->form->title)
            ->line('Copy: '.$this->serial())
            ->line('Your step: '.$this->step->label.' (step '.$this->step->position.')')
            ->action('Open the copy', $this->copyUrl())
            ->line('The answers are only shown in Dot.Forms, after you sign in.')
            ->salutation('Dot.Forms')
            ->line('[Stop emails for this form]('.$mute.'). You will still see copies waiting for you in Dot.Forms.');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'approval.step_opened',
            'form_id' => $this->form->id,
            'form_title' => $this->form->title,
            'submission_id' => $this->submission->id,
            'serial' => $this->serial(),
            'step' => $this->step->label,
            'url' => $this->copyUrl(),
        ];
    }

    private function serial(): string
    {
        return sprintf('FRM-%03d/%d', $this->form->id, $this->submission->id);
    }

    private function copyUrl(): string
    {
        return route('teams.forms.submissions', ['team' => $this->form->team_id, 'form' => $this->form->id, 'copy' => $this->submission->id]);
    }
}
