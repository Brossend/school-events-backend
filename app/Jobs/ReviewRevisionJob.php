<?php

namespace App\Jobs;

use App\Models\ScenarioRevision;
use App\Services\Llm\ReviewedScenarioProvider;
use App\Services\Llm\RevisionAi;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReviewRevisionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 200;

    public function __construct(public string $revisionId, public string $token, public array $sections, public string $wish) {}

    public function handle(ReviewedScenarioProvider $provider): void
    {
        $revision = ScenarioRevision::findOrFail($this->revisionId);
        if ($revision->scenario->current_revision_id !== $revision->id || (RevisionAi::read($revision)['task']['id'] ?? null) !== $this->token) {
            return;
        }
        $review = $provider->suggest($revision->scenario->scenarioRequest, $revision->content_payload, $this->sections, $this->wish);
        RevisionAi::finish($revision, $this->token, $review, $this->sections);
    }

    public function failed(?\Throwable $error): void
    {
        if ($revision = ScenarioRevision::find($this->revisionId)) {
            RevisionAi::finish($revision, $this->token, null, $this->sections);
        }
    }
}
