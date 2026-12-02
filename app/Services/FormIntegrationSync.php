<?php

namespace App\Services;

use App\Models\Form;
use App\Models\FormIntegration;

/**
 * Turns the webhook addresses typed in the builder into integration rows, and records an approver's decision on one. Moved out
 * of the Livewire builder (EA-8, Q-02): it is persistence, not presentation. Who may approve is checked by the caller.
 */
class FormIntegrationSync
{
    private const SLOTS = [
        'webhook_url' => 'webhook',
        'slack_webhook_url' => 'slack',
        'zapier_webhook_url' => 'zapier',
        'make_webhook_url' => 'make',
        'crm_webhook_url' => 'crm',
    ];

    /**
     * A new or changed address waits for a second person's approval. An unchanged active one is left alone, and a blank one
     * removes the integration.
     *
     * @param  array<string, mixed>  $settings
     */
    public function sync(Form $form, array $settings, ?int $proposedBy): void
    {
        foreach (self::SLOTS as $settingsKey => $type) {
            $url = trim((string) ($settings[$settingsKey] ?? ''));
            $existing = $form->integrations()->where('type', $type)->first();

            if ($url === '') {
                $existing?->delete();

                continue;
            }

            if ($existing && $existing->url === $url && $existing->status === 'active') {
                // Unchanged active URL -- no-op, does not re-trigger review.
                continue;
            }

            if ($existing) {
                $existing->update([
                    'url' => $url,
                    'status' => 'pending_approval',
                    'rejected_reason' => null,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                ]);
            } else {
                FormIntegration::create([
                    'form_id' => $form->id,
                    'type' => $type,
                    'url' => $url,
                    'status' => 'pending_approval',
                    'proposed_by' => $proposedBy,
                ]);
            }
        }
    }

    public function approve(Form $form, string $type, ?int $reviewedBy): void
    {
        $integration = $form->integrations()->where('type', $type)->first();

        if (! $integration || $integration->status !== 'pending_approval') {
            return;
        }

        $integration->update(['status' => 'active', 'reviewed_by' => $reviewedBy, 'reviewed_at' => now()]);
    }

    public function reject(Form $form, string $type, string $reason, ?int $reviewedBy): void
    {
        $integration = $form->integrations()->where('type', $type)->first();

        if (! $integration || $integration->status !== 'pending_approval') {
            return;
        }

        $integration->update(['status' => 'rejected', 'rejected_reason' => $reason, 'reviewed_by' => $reviewedBy, 'reviewed_at' => now()]);
    }
}
