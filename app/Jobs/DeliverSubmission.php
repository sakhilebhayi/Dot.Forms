<?php

namespace App\Jobs;

use App\Models\FormDelivery;
use App\Services\FormSubmissionIntegrationDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends one copy to one connected service (EA-4, E-08). Runs on the notifications queue,
 * which the cron line `queue:work` drains even under the essential-only cron order.
 */
class DeliverSubmission implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 30;

    public function __construct(public int $deliveryId)
    {
        $this->onQueue((string) config('dotforms.queues.notifications', 'notifications'));
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(FormSubmissionIntegrationDispatcher $dispatcher): void
    {
        $delivery = FormDelivery::query()->find($this->deliveryId);

        if ($delivery === null || in_array($delivery->status, [FormDelivery::SENT, FormDelivery::BLOCKED], true)) {
            return;
        }

        $dispatcher->deliver($delivery);
    }
}
