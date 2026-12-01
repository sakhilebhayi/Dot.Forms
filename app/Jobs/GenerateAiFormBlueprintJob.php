<?php

namespace App\Jobs;

use App\Services\Ai\AiFormGenerator;
use App\Support\AiResults;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class GenerateAiFormBlueprintJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $prompt, public ?string $token = null)
    {
        $this->onQueue((string) config('dotforms.queues.ai', 'ai'));
    }

    public function handle(AiFormGenerator $generator): array
    {
        $result = $generator->generate($this->prompt);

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
