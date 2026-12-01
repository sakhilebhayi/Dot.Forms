<?php

namespace App\Jobs;

use App\Models\Form;
use App\Services\Ai\AiSubmissionAnalyzer;
use App\Support\AiResults;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class AnalyzeFormSubmissionsJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public Form $form, public int $limit = 100, public ?string $token = null)
    {
        $this->onQueue((string) config('dotforms.queues.ai', 'ai'));
    }

    public function handle(AiSubmissionAnalyzer $analyzer): array
    {
        $submissions = $this->form->submissions()->latest('submitted_at')->take($this->limit)->get();

        $result = $analyzer->analyze($this->form->fresh('fields'), $submissions);

        if ($this->token !== null) {
            AiResults::finish($this->token, $result);
        }

        return $result;
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->token !== null) {
            AiResults::fail($this->token);
        }
    }
}
