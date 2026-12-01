<?php

namespace Tests\Feature;

use App\Models\AiWorkflow;
use App\Models\CommerceSite;
use App\Models\ProductQuestion;
use App\Models\ProductQuestionDraftRequest;
use App\Services\N8n\N8nDraftWorkflowClient;
use App\Services\ProductQuestions\N8nProductQuestionDraftService;
use App\Services\ProductQuestions\ProductQuestionDraftInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductQuestionDefaultWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_switch_preserves_explicit_old_requests_and_uses_candidate_prompt_and_webhook(): void
    {
        $site = CommerceSite::create(['site_key' => 'dressafford', 'name' => 'DressAfford', 'admin_api_url' => 'https://example.test', 'api_token' => 'test']);
        $question = ProductQuestion::create(['commerce_site_id' => $site->id, 'external_id' => 99131, 'sn' => 'test', 'question' => 'Can you shorten the skirt?', 'reply_status' => 'unanswered', 'raw_payload' => [], 'synced_at' => now()]);
        $input = app(ProductQuestionDraftInput::class);
        $old = $input->capture($question, workflowVersion: '1.1.0');
        AiWorkflow::create([
            'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY,
            'workflow_version' => '1.3.1', 'prompt_version' => 'n8n-qa-requests-v1',
            'status' => 'evaluating', 'allowed_actions' => [],
        ]);
        config(['services.n8n.product_question_workflow_version' => '1.3.1']);
        $current = $input->capture($question);
        $this->assertSame('1.3.1', N8nProductQuestionDraftService::defaultWorkflowVersion());
        $this->assertSame('1.3.1', $current['snapshot']['workflow']['version']);
        $this->assertSame('n8n-qa-requests-v1', $current['snapshot']['workflow']['prompt_version']);
        $this->assertArrayHasKey('request_contract_version', $current['snapshot']['workflow']);
        $this->assertNotSame($old['hash'], $current['hash']);
        $this->assertSame($old['hash'], $input->capture($question, workflowVersion: '1.1.0')['hash']);

        config(['services.n8n.base_url' => 'https://n8n.test', 'services.n8n.webhook_token' => 'test']);
        Http::fake(['*' => Http::response([], 200)]);
        $request = ProductQuestionDraftRequest::create([
            'request_id' => 'default-version-test', 'product_question_id' => $question->id,
            'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY,
            'workflow_version' => $current['snapshot']['workflow']['version'], 'status' => 'queued',
        ]);
        app(N8nDraftWorkflowClient::class)->trigger($request);
        Http::assertSent(fn ($call) => $call->url() === 'https://n8n.test/webhook/product-question-draft-requests-v131'
            && $call['workflow_version'] === '1.3.1');
    }
}
