<?php

namespace App\Services;

use App\Jobs\DeliverSubmission;
use App\Models\Form;
use App\Models\FormDelivery;
use App\Models\FormIntegration;
use App\Models\FormSubmission;
use App\Services\Ai\AiCrmFieldMapper;
use App\Support\SsrfGuard;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class FormSubmissionIntegrationDispatcher
{
    public function __construct(protected AiCrmFieldMapper $crmMapper) {}

    /**
     * EA-4 (E-08): one delivery per active integration, recorded and sent by a queued job
     * with retries -- never inside the respondent's request, where a slow endpoint once
     * held the page for up to 40 seconds and a failure was simply lost.
     */
    public function dispatch(Form $form, FormSubmission $submission): void
    {
        $types = $form->integrations()->where('status', 'active')->pluck('type')->unique();

        foreach ($types as $type) {
            $delivery = FormDelivery::query()->firstOrCreate(
                ['form_submission_id' => $submission->id, 'integration_type' => (string) $type],
                ['form_id' => $form->id, 'status' => FormDelivery::PENDING],
            );

            if ($delivery->wasRecentlyCreated) {
                DeliverSubmission::dispatch($delivery->id)->afterCommit();
            }
        }
    }

    /** What a connected service receives for one copy. */
    public function payload(Form $form, FormSubmission $submission): array
    {
        $settings = is_array($form->settings) ? $form->settings : [];
        $crmProvider = (string) ($settings['crm_provider'] ?? 'generic');

        return [
            'event' => 'form.submitted',
            'form' => [
                'id' => $form->id,
                'title' => $form->title,
                'slug' => $form->slug,
            ],
            'submission' => [
                'id' => $submission->id,
                'submitted_at' => optional($submission->submitted_at)?->toIso8601String(),
                // EA-3 (D-08): device details leave Dot.Forms only when the owner chose so.
                'ip_address' => ($settings['integrations_include_device'] ?? false) ? $submission->ip_address : null,
                'user_agent' => ($settings['integrations_include_device'] ?? false) ? $submission->user_agent : null,
                'data' => $submission->data,
                'resolved_data' => $this->resolvedData($form, $submission),
            ],
            'crm' => $this->crmMapper->map($form, $submission, $crmProvider),
        ];
    }

    /**
     * Sends one delivery. Throws on a failed attempt so the queue retries it; records the
     * outcome either way. A target that is no longer safe, or an integration that was
     * switched off, is recorded as blocked and never retried.
     */
    public function deliver(FormDelivery $delivery): void
    {
        $submission = FormSubmission::query()->find($delivery->form_submission_id);
        /** @var Form|null $form */
        $form = $submission ? Form::withoutTeamScope()->with('fields')->find($submission->form_id) : null;
        $integration = $form?->integrations()->where('type', $delivery->integration_type)->where('status', 'active')->first();

        if (! $form || ! $submission || ! $integration) {
            $delivery->update(['status' => FormDelivery::BLOCKED, 'last_error' => 'The integration is no longer active.']);

            return;
        }

        if ($integration->type === FormIntegration::INFODOT_PROCESS) {
            $this->deliverToInfoDot($delivery, $form, $submission);

            return;
        }

        $url = (string) $integration->url;
        // Re-checked at send time and the connection pinned to the checked address (S-09):
        // a DNS answer that changes between the check and the request cannot be used.
        $target = SsrfGuard::pinnedTarget($url);

        if ($target === null) {
            Log::warning('Form webhook dispatch blocked: target resolves to a non-public address', ['form_id' => $form->id, 'url' => $url]);
            $delivery->update(['status' => FormDelivery::BLOCKED, 'last_error' => 'The address is not a public internet address.']);

            return;
        }

        $body = (string) json_encode($this->payload($form, $submission));
        $timestamp = (string) now()->timestamp;
        $headers = ['Content-Type' => 'application/json', 'User-Agent' => 'Dot.Forms-Webhook/1'];

        // S-10: every delivery is signed, so the receiver can prove it came from here and
        // refuse a replay older than a few minutes: HMAC-SHA256 over "{timestamp}.{body}".
        if (filled($integration->signing_secret)) {
            $headers['X-DotForms-Timestamp'] = $timestamp;
            $headers['X-DotForms-Signature'] = 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, (string) $integration->signing_secret);
        }

        $delivery->increment('attempts');

        try {
            $response = Http::timeout(8)
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.(str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'])]],
                ])
                ->withHeaders($headers)
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (Throwable $exception) {
            $delivery->update(['status' => FormDelivery::FAILED, 'last_error' => mb_substr(class_basename($exception).': '.$exception->getMessage(), 0, 250)]);

            throw $exception;
        }

        if ($response->successful()) {
            $delivery->update(['status' => FormDelivery::SENT, 'last_status_code' => $response->status(), 'last_error' => null, 'delivered_at' => now()]);

            return;
        }

        $delivery->update(['status' => FormDelivery::FAILED, 'last_status_code' => $response->status(), 'last_error' => 'HTTP '.$response->status()]);

        throw new \RuntimeException('Delivery answered HTTP '.$response->status());
    }

    /**
     * Tells InfoDot a copy arrived, so it starts the business process linked to this form. Only a reference leaves:
     * the copy's number, when it came in, and a link to the desk, never an answer. InfoDot starts one run per copy however
     * often it is told. A refusal (the link was removed in InfoDot, or the business left) is final; anything else is
     * retried by the queue.
     */
    protected function deliverToInfoDot(FormDelivery $delivery, Form $form, FormSubmission $submission): void
    {
        $company = $form->team?->infodot_team_uuid;

        if (! Connect::enabled() || ! is_string($company) || $company === '') {
            $delivery->update(['status' => FormDelivery::BLOCKED, 'last_error' => 'Dot Connect is off or the business is not linked to InfoDot.']);

            return;
        }

        $delivery->increment('attempts');

        try {
            $response = app(Hub::class)->request()->post('/process-starts', [
                'company' => $company,
                'form' => (string) $form->id,
                'form_title' => mb_substr((string) $form->title, 0, 200),
                'submission' => (string) $submission->id,
                'submitted_at' => optional($submission->submitted_at ?? $submission->created_at)?->toIso8601String(),
                'link' => route('teams.forms.submissions', [$form->team_id, $form->id]),
            ]);
        } catch (Throwable $exception) {
            $delivery->update(['status' => FormDelivery::FAILED, 'last_error' => mb_substr('InfoDot could not be reached: '.class_basename($exception), 0, 250)]);

            throw $exception;
        }

        if ($response->successful()) {
            $delivery->update(['status' => FormDelivery::SENT, 'last_status_code' => $response->status(), 'last_error' => null, 'delivered_at' => now()]);

            return;
        }

        if ($response->clientError() && $response->status() !== 429) {
            $delivery->update(['status' => FormDelivery::BLOCKED, 'last_status_code' => $response->status(), 'last_error' => 'InfoDot did not start a process ('.$response->json('error', 'HTTP '.$response->status()).').']);

            return;
        }

        $delivery->update(['status' => FormDelivery::FAILED, 'last_status_code' => $response->status(), 'last_error' => 'HTTP '.$response->status()]);

        throw new \RuntimeException('InfoDot answered HTTP '.$response->status());
    }

    protected function resolvedData(Form $form, FormSubmission $submission): array
    {
        $resolved = [];

        foreach ($form->fields as $field) {
            // Two fields can share a label: the second gets its position as a suffix instead of overwriting the first.
            $key = array_key_exists($field->label, $resolved) ? $field->label.' ('.$field->order.')' : $field->label;
            $resolved[$key] = $submission->data[$field->id] ?? null;
        }

        return $resolved;
    }
}
