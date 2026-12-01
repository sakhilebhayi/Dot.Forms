<?php

namespace App\Notifications;

use App\Models\Form;
use App\Models\FormSubmission;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * "A new copy arrived" (EA-4): by email and in the in-app notification list. Carries no
 * answers -- only the form, the copy number and a link to it in the desk, where access is
 * checked. Queued on the notifications queue (drained by `queue:work` even under the
 * essential-only cron order), retried with backoff.
 */
class NewFormSubmissionNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(
        protected Form $form,
        protected FormSubmission $submission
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
        return ['mail', 'database'];
    }

    /** @return array<string, string> */
    public function viaQueues(): array
    {
        $queue = (string) config('dotforms.queues.notifications', 'notifications');

        return ['mail' => $queue, 'database' => $queue];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $serial = sprintf('FRM-%03d/%d', $this->form->id, $this->submission->id);
        $when = $this->submission->submitted_at?->copy()->setTimezone((string) config('dotforms.forms.timezone', 'Africa/Johannesburg'));
        $mute = URL::signedRoute('forms.notifications.mute', ['form' => $this->form->id, 'user' => $notifiable->getKey()]);

        return (new MailMessage)
            ->subject('New copy for '.$this->form->title.' ('.$serial.')')
            ->greeting('A new copy arrived')
            ->line('Form: '.$this->form->title)
            ->line('Copy: '.$serial)
            ->line('Lodged: '.($when ? $when->format('j M Y, H:i').' (South Africa time)' : 'just now'))
            ->action('Open the copy', $this->copyUrl())
            ->line('The answers are only shown in Dot.Forms, after you sign in.')
            ->salutation('Dot.Forms')
            ->line('[Stop these emails for this form]('.$mute.')');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'copy.lodged',
            'form_id' => $this->form->id,
            'form_title' => $this->form->title,
            'submission_id' => $this->submission->id,
            'serial' => sprintf('FRM-%03d/%d', $this->form->id, $this->submission->id),
            'url' => $this->copyUrl(),
        ];
    }

    private function copyUrl(): string
    {
        return route('teams.forms.submissions', ['team' => $this->form->team_id, 'form' => $this->form->id, 'copy' => $this->submission->id]);
    }
}
