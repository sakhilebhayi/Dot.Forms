<?php

namespace App\Notifications;

use App\Models\Form;
use App\Models\FormSubmission;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Approval chains A3: tells the person who sent a copy in how it ended, only where the form turns this on (decision 3).
 *
 * It waits UNDO_WINDOW_MINUTES before going, and goes only if the copy still carries the same stamp then, so an undo in the
 * meantime stops it. It carries the form, the copy number, the outcome and, for a rejection, the reason the approver wrote
 * for the sender; never the answers, and no link into the desk, which the sender cannot open.
 */
class ApprovalOutcomeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const UNDO_WINDOW_MINUTES = 10;

    public int $tries = 5;

    public function __construct(
        protected Form $form,
        protected FormSubmission $submission,
        protected string $decision,
        protected ?string $reason = null,
    ) {
        $this->afterCommit();
        $this->delay(now()->addMinutes(self::UNDO_WINDOW_MINUTES));
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** @return array<string, string> */
    public function viaQueues(): array
    {
        return ['mail' => (string) config('dotforms.queues.notifications', 'notifications')];
    }

    /** Goes only if the copy still carries this stamp: an undo within the window stops it. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return FormSubmission::query()->whereKey($this->submission->id)->value('decision') === $this->decision;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $serial = sprintf('FRM-%03d/%d', $this->form->id, $this->submission->id);
        $approved = $this->decision === 'approved';

        $mail = (new MailMessage)
            ->subject(($approved ? 'Approved' : 'Not approved').': '.$this->form->title.' ('.$serial.')')
            ->greeting($approved ? 'Your submission was approved' : 'Your submission was not approved')
            ->line('Form: '.$this->form->title)
            ->line('Your reference: '.$serial);

        if (! $approved && filled($this->reason)) {
            $mail->line('The reason given: '.$this->reason);
        }

        return $mail->line('Reply to whoever asked you to fill in this form if you have questions.')->salutation('Dot.Forms');
    }
}
