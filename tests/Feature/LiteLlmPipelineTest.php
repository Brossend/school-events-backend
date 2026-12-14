<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ExecuteGenerationRunJob;
use App\Jobs\GenerateComparisonJob;
use App\Models\GenerationRun;
use App\Models\Scenario;
use App\Models\ScenarioRequest;
use App\Models\School;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Services\Llm\ComparisonGenerationService;
use App\Services\Llm\LlmRuntime;
use App\Services\Llm\PedagogicalQualityGate;
use App\Services\Llm\ReviewedScenarioProvider;
use App\Services\ScenarioComparisonService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

// Intentionally no enclosing DatabaseTransactions: enforce HTTP at transactionLevel=0.
// All retained records are isolated synthetic LLM001 test data.
class LiteLlmPipelineTest extends TestCase
{
    private School $school;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['llm.provider' => 'litellm', 'llm.api_key' => 'unit-only-not-a-live-key', 'llm.model' => 'unit-model',
            'llm.base_url' => 'https://gateway.example.test/v1', 'llm.max_retry_wait' => 0, 'llm.repair_passes' => 0]);
        $this->school = School::create(['name' => 'LLM001 synthetic PHPUnit '.Str::uuid(), 'region_code' => '66', 'city' => 'Тестовый город', 'inn' => (string) random_int(1000000000, 9999999999), 'settings' => []]);
        $this->teacher = User::factory()->create(['name' => 'LLM001 synthetic PHPUnit teacher']);
        SchoolMembership::create(['school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'role' => 'teacher', 'is_default' => true]);
    }

    private function requestFixture(string $scale = 'class_level'): ScenarioRequest
    {
        $request = LiteLlmProviderTest::requestFixture($scale);
        $request->school_id = $this->school->id;
        $request->user_id = $this->teacher->id;
        $request->save();

        return $request;
    }

    public function test_three_scales_pass_full_pipeline_and_reexecuting_job_does_not_call_again(): void
    {
        foreach (['class_level', 'all_school', 'family_community'] as $scale) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            $request = $this->requestFixture($scale);
            $payload = LiteLlmProviderTest::readyPayload($request);
            Http::fake(['*' => function ($httpRequest) use ($payload) {
                if ($httpRequest['response_format']['json_schema']['name'] === 'school_expert_review') {
                    return Http::response($this->review());
                }
                $this->assertSame(0, DB::transactionLevel());

                return Http::response(LiteLlmProviderTest::completion($payload));
            }]);
            $run = GenerationRun::create(['scenario_request_id' => $request->id, ...LlmRuntime::metadata(), 'status' => 'queued', 'attempts' => 3, 'created_at' => now()]);
            $job = new ExecuteGenerationRunJob($run->id);
            app()->call([$job, 'handle']);
            app()->call([$job, 'handle']);
            $run->refresh();
            $this->assertSame('completed', $run->status);
            $this->assertSame(3, $run->attempts);
            $this->assertSame('litellm', $run->provider_name);
            $this->assertSame('actual-resolved-model', $run->model_identifier);
            $this->assertSame(34, $run->prompt_tokens);
            $this->assertSame(1, Scenario::where('scenario_request_id', $request->id)->count());
            $scenario = Scenario::where('scenario_request_id', $request->id)->firstOrFail();
            $this->assertSame(1, $scenario->currentRevision->version_number);
            $this->assertSame($scale, $scenario->currentRevision->format['scale']);
            $this->assertNotNull($scenario->currentRevision->moderationState);
            Http::assertSentCount(2);
        }
    }

    public function test_missing_fields_and_semantic_errors_are_not_persisted_as_scenarios(): void
    {
        foreach (['schema', 'semantic'] as $kind) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            $request = $this->requestFixture();
            $payload = LiteLlmProviderTest::readyPayload($request);
            if ($kind === 'schema') {
                unset($payload['concept']);
            } else {
                $payload['stages'][0]['duration_minutes']++;
            }
            Http::fake(['*' => Http::response(LiteLlmProviderTest::completion($payload))]);
            $run = GenerationRun::create(['scenario_request_id' => $request->id, ...LlmRuntime::metadata(), 'status' => 'queued', 'attempts' => 0, 'created_at' => now()]);
            app()->call([new ExecuteGenerationRunJob($run->id), 'handle']);
            $this->assertSame('failed', $run->refresh()->status);
            $this->assertSame('VALIDATION_FAILED', $run->error_code);
            $this->assertStringContainsString($kind === 'schema' ? 'generation_schema' : 'RULE_TIMING_SUM_MISMATCH', $run->error_message);
            $this->assertSame(31, $run->completion_tokens);
            $this->assertSame(0, Scenario::where('scenario_request_id', $request->id)->count());
        }
    }

    public function test_same_http_idempotency_key_reuses_paid_result_and_metadata(): void
    {
        $request = $this->requestFixture();
        Http::fake(['*' => Http::sequence()->push(LiteLlmProviderTest::completion(LiteLlmProviderTest::readyPayload($request)))->push($this->review())]);
        $key = (string) Str::uuid();
        $this->actingAs($this->teacher, 'web');
        $headers = ['X-School-Id' => $this->school->id, 'Idempotency-Key' => $key];
        $first = $this->postJson('/api/v1/scenario-requests/'.$request->id.'/generate', [], $headers)->assertStatus(202);
        $runId = $first->json('data.run_id');
        $this->postJson('/api/v1/scenario-requests/'.$request->id.'/generate', [], $headers)->assertStatus(202)->assertJsonPath('data.run_id', $runId);
        $this->assertSame('litellm', GenerationRun::findOrFail($runId)->provider_name);
        $scenario = Scenario::where('scenario_request_id', $request->id)->firstOrFail();
        $this->getJson('/api/v1/scenarios/'.$scenario->id, ['X-School-Id' => $this->school->id])
            ->assertOk()->assertJsonPath('data.quality_review.ai_review.status', 'passed')->assertJsonPath('data.generation.provider_name', 'litellm')
            ->assertJsonPath('data.generation.model_identifier', 'actual-resolved-model');
        Http::assertSentCount(2);
    }

    public function test_ab_is_durable_idempotent_and_generates_two_distinct_prompts_outside_transactions(): void
    {
        config(['queue.default' => 'redis']);
        Queue::fake();
        $request = $this->requestFixture();
        $prompts = [];
        Http::fake(['*' => function ($httpRequest) use ($request, &$prompts) {
            $this->assertSame(0, DB::transactionLevel());
            if ($httpRequest['response_format']['json_schema']['name'] === 'school_expert_review') {
                return Http::response($this->review());
            }
            $prompts[] = $httpRequest['messages'][0]['content'];

            return Http::response(LiteLlmProviderTest::completion(LiteLlmProviderTest::readyPayload($request)));
        }]);
        $service = app(ScenarioComparisonService::class);
        $key = (string) Str::uuid();
        $comparison = $service->createComparison($this->school, $this->teacher, $request, 'universal_vs_personalized', true, $key);
        $this->assertSame('pending', $comparison->status);
        Http::assertNothingSent();
        Queue::assertPushed(GenerateComparisonJob::class, 1);
        $this->assertSame($comparison->id, $service->createComparison($this->school, $this->teacher, $request, 'universal_vs_personalized', true, $key)->id);
        app(ComparisonGenerationService::class)->execute($comparison->id);
        app(ComparisonGenerationService::class)->execute($comparison->id);
        $comparison->refresh();
        $this->assertSame('completed', $comparison->status);
        $this->assertNotNull($comparison->variant_a_revision_id);
        $this->assertNotNull($comparison->variant_b_revision_id);
        $this->assertNotSame($prompts[0], $prompts[1]);
        Http::assertSentCount(4);
        foreach ($comparison->differences_summary['generation_run_ids'] as $runId) {
            $this->assertSame('actual-resolved-model', GenerationRun::findOrFail($runId)->model_identifier);
        }
        $this->assertSame($comparison->id, $service->createComparison($this->school, $this->teacher, $request, 'universal_vs_personalized', true, $key)->id);
        Http::assertSentCount(4);
    }

    public function test_ab_partial_failure_preserves_usage_and_never_claims_completed(): void
    {
        config(['queue.default' => 'redis']);
        Queue::fake();
        $request = $this->requestFixture();
        Http::fake(['*' => Http::sequence()->push(LiteLlmProviderTest::completion(LiteLlmProviderTest::readyPayload($request)))->push($this->review())->push([], 401)]);
        $comparison = app(ScenarioComparisonService::class)->createComparison($this->school, $this->teacher, $request, 'universal_vs_personalized', true);
        app(ComparisonGenerationService::class)->execute($comparison->id);
        $comparison->refresh();
        $this->assertSame('failed', $comparison->status);
        $this->assertNull($comparison->variant_a_scenario_id);
        $runA = GenerationRun::findOrFail($comparison->differences_summary['generation_run_ids']['A']);
        $this->assertSame(34, $runA->prompt_tokens);
        $this->assertSame('failed', $runA->status);
        $this->assertSame('LLM_AUTHENTICATION_FAILED', $comparison->differences_summary['error_code']);
    }

    public function test_worker_interrupt_is_terminal_and_safe(): void
    {
        $request = $this->requestFixture();
        $run = GenerationRun::create(['scenario_request_id' => $request->id, ...LlmRuntime::metadata(), 'status' => 'running', 'attempts' => 1, 'created_at' => now()]);
        (new ExecuteGenerationRunJob($run->id))->failed(new \RuntimeException('sensitive internal detail'));
        $this->assertSame('LLM_EXECUTION_INTERRUPTED', $run->refresh()->error_code);
        $this->assertStringNotContainsString('sensitive internal detail', $run->error_message);
        app()->call([new ExecuteGenerationRunJob($run->id), 'handle']);
        Http::assertNothingSent();
    }

    public function test_provider_change_after_enqueue_cannot_substitute_mock(): void
    {
        $request = $this->requestFixture();
        $run = GenerationRun::create(['scenario_request_id' => $request->id, ...LlmRuntime::metadata(), 'status' => 'queued', 'attempts' => 0, 'created_at' => now()]);
        config(['llm.provider' => 'mock']);
        app()->call([new ExecuteGenerationRunJob($run->id), 'handle']);
        $this->assertSame('LLM_CONFIGURATION_CHANGED', $run->refresh()->error_code);
        $this->assertSame('litellm', $run->provider_name);
        $this->assertSame(0, Scenario::where('scenario_request_id', $request->id)->count());
        Http::assertNothingSent();
    }

    private function review(?string $replacement = null, string $path = '$.materials.presentation_slides.0.bullet_points.0'): array
    {
        $checks = array_fill_keys(ReviewedScenarioProvider::CHECKS, 'ok');
        $issues = [];
        if ($replacement !== null) {
            $checks['facts'] = 'fix';
            $issues[] = ['category' => 'facts', 'path' => $path, 'reason' => 'Уточните исторический факт.', 'replacement' => $replacement];
        }

        return LiteLlmProviderTest::completion(compact('checks', 'issues'));
    }

    private function reviewedDraft(array $responses): array
    {
        config(['llm.repair_passes' => 2, 'llm.max_attempts' => 1]);
        $request = $this->requestFixture();
        $payload = LiteLlmProviderTest::readyPayload($request);
        $payload['materials']['presentation_slides'][0]['bullet_points'][0] = 'Первая Конституция РФ была принята в 1993 году.';
        $sequence = Http::sequence()->push(LiteLlmProviderTest::completion($payload));
        foreach ($responses as $response) {
            $sequence->push($response, $response === null ? 503 : 200);
        }
        Http::fake(['*' => $sequence]);
        $run = GenerationRun::create(['scenario_request_id' => $request->id, ...LlmRuntime::metadata(), 'status' => 'queued', 'attempts' => 0, 'created_at' => now()]);
        app()->call([new ExecuteGenerationRunJob($run->id), 'handle']);
        $this->assertSame('completed', $run->refresh()->status, $run->error_message ?? '');
        $revision = Scenario::where('scenario_request_id', $request->id)->firstOrFail()->currentRevision;

        return [$revision, app(PedagogicalQualityGate::class)->forRevision($revision)];
    }

    public function test_rewrite_outside_requested_section_and_failed_retry_keep_original_review(): void
    {
        [$revision] = $this->reviewedDraft([$this->review(), $this->review('Не менять слайды.'), null]);
        $scenario = $revision->scenario;
        $url = "/api/v1/scenarios/{$scenario->id}/revisions/1/ai-review";
        $this->actingAs($this->teacher)->withHeader('If-Match', (string) $scenario->optimistic_lock_version);
        $this->postJson($url, ['action' => 'rewrite', 'sections' => ['concept']])->assertOk();
        $this->getJson($url)->assertJsonPath('data.empty', true)->assertJsonPath('data.items', []);
        $this->postJson($url, ['action' => 'review'])->assertOk();
        $this->getJson($url)->assertJsonPath('data.failed', true)->assertJsonPath('data.status', 'passed');
        $this->assertSame(1, $scenario->revisions()->count());
        $this->assertFalse(app(PedagogicalQualityGate::class)->blocksUse($revision));
    }

    public function test_review_preview_is_read_only_until_selection_and_reject_persists(): void
    {
        $text = 'Прочитайте статью документа и обсудите её с классом.';
        $editorResponse = LiteLlmProviderTest::completion([
            'checks' => ['pedagogy' => 'fix'],
            'issues' => [['category' => 'pedagogy', 'path' => 'materials.presentation_slides.0.bullet_points.0',
                'reason' => 'Сделать задание конкретнее.', 'replacement' => $text]],
        ]);
        [$revision] = $this->reviewedDraft([$this->review(), $this->review($text), $editorResponse]);
        $scenario = $revision->scenario;
        $url = "/api/v1/scenarios/{$scenario->id}/revisions/1";
        $this->actingAs($this->teacher)->withHeader('If-Match', (string) $scenario->optimistic_lock_version);
        $this->postJson($url.'/ai-review', ['action' => 'review'])->assertOk();
        $state = $this->getJson($url.'/ai-review')->assertOk()->json('data');
        $this->assertSame($text, $state['items'][0]['replacement']);
        $this->assertSame(1, $scenario->revisions()->count());
        $selection = ['proposal' => $state['proposal'], 'indexes' => [0]];
        $this->postJson($url.'/ai-review', ['action' => 'reject'] + $selection)->assertOk();
        $this->getJson($url.'/ai-review')->assertJsonPath('data.items.0.dismissed', true);
        $this->patchJson($url, ['ai_selection' => $selection])->assertStatus(409);
        $this->postJson($url.'/ai-review', ['action' => 'rewrite', 'sections' => ['materials']])->assertOk();
        $selection['proposal'] = $this->getJson($url.'/ai-review')->json('data.proposal');
        $this->patchJson($url, ['ai_selection' => $selection])->assertSuccessful();
        $expected = $revision->content_payload;
        $expected['materials']['presentation_slides'][0]['bullet_points'][0] = $text;
        $this->assertEquals($expected, $scenario->refresh()->currentRevision->content_payload);
        $this->patchJson($url, ['ai_selection' => $selection])->assertStatus(409);
    }

    public function test_review_repairs_and_rechecks_without_a_claim_registry(): void
    {
        $fixed = 'Действующая Конституция Российской Федерации принята в 1993 году.';
        [$revision,$report] = $this->reviewedDraft([$this->review($fixed, 'materials.presentation_slides[0].bullet_points[0]'), $this->review()]);
        $this->assertSame('passed', $report['ai_review']['status']);
        $this->assertSame(1, $report['ai_review']['corrected']);
        $this->assertSame($fixed, $revision->content_payload['materials']['presentation_slides'][0]['bullet_points'][0]);
        $this->assertFalse(app(PedagogicalQualityGate::class)->blocksUse($revision));
        Http::assertSentCount(3);
    }

    public function test_two_repairs_leave_unresolved_draft_blocked(): void
    {
        [$revision,$report] = $this->reviewedDraft([$this->review('Уточняем формулировку по источнику.'), $this->review('Сопоставьте тексты документов.'), $this->review('Третий вариант недопустим.')]);
        $this->assertSame('needs_revision', $report['ai_review']['status']);
        $this->assertSame(2, $report['ai_review']['cycles']);
        $this->assertSame(0, $report['ai_review']['corrected']);
        $this->assertTrue(app(PedagogicalQualityGate::class)->blocksUse($revision));
        Http::assertSentCount(4);
    }

    public function test_review_outage_does_not_discard_draft_or_show_pass(): void
    {
        [, $report] = $this->reviewedDraft([null]);
        $this->assertSame('unavailable', $report['ai_review']['status']);
        $this->assertSame([], $report['ai_review']['checks']);
    }

    public function test_malformed_review_is_never_an_approval(): void
    {
        [, $report] = $this->reviewedDraft([LiteLlmProviderTest::completion(['checks' => [], 'issues' => []])]);
        $this->assertSame('unavailable', $report['ai_review']['status']);
    }

    public function test_expert_cannot_override_timing(): void
    {
        [$revision,$report] = $this->reviewedDraft([$this->review('99', '$.format.total_duration_minutes')]);
        $this->assertSame(45, $revision->total_duration_minutes);
        $this->assertSame('blocked', $report['status']);
    }

    public function test_cultural_study_is_available_without_certifying_an_invented_source(): void
    {
        config(['queue.default' => 'redis']);
        Queue::fake();
        $request = $this->requestFixture();
        $scenario = LiteLlmProviderTest::completion(LiteLlmProviderTest::readyPayload($request));
        Http::fake(['*' => Http::sequence()->push($scenario)->push($this->review())->push($scenario)->push($this->review())]);
        $service = app(ScenarioComparisonService::class);
        $comparison = $service->createComparison($this->school, $this->teacher, $request, 'cultural_context', true);
        app(ComparisonGenerationService::class)->execute($comparison->id);
        $comparison->refresh();
        $this->assertSame('completed', $comparison->status);
        $this->assertSame('EXPLORATION', $comparison->differences_summary['evidence_gate_status']);
        $this->assertTrue($service->isCulturalAvailable($comparison));
        $this->assertEmpty($comparison->variant_b_payload['cultural_claims']);
        Http::assertSentCount(4);
    }

    public function test_edited_revision_does_not_inherit_approval_or_clear_an_unchanged_error(): void
    {
        [$revision] = $this->reviewedDraft([$this->review('')]);
        $edited = $revision->replicate();
        $edited->version_number = 2;
        $edited->source_generation_run_id = null;
        $edited->content_payload = ['concept' => 'Обновлённая тема'] + $revision->content_payload;
        $gate = app(PedagogicalQualityGate::class);
        $report = $gate->forRevision($edited);
        $this->assertSame('edited', $report['ai_review']['status']);
        $this->assertSame('blocked', $report['status']);
        $fixed = $edited->content_payload;
        $fixed['materials']['presentation_slides'][0]['bullet_points'][0] = 'Прочитайте статью документа.';
        $edited->content_payload = $fixed;
        $this->assertSame('requires_review', $gate->forRevision($edited)['status']);
    }
}
