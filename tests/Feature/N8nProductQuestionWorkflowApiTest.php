<?php

namespace Tests\Feature;

use App\Models\AiWorkflow;
use App\Models\CommerceProduct;
use App\Models\CommerceSite;
use App\Models\KnowledgeArticle;
use App\Models\N8nWorkflowExecution;
use App\Models\ProductQuestionAnalysis;
use App\Models\ProductQuestionDraft;
use App\Models\ProductQuestionDraftRequest;
use App\Services\ProductQuestions\N8nProductQuestionDraftService;
use App\Services\ProductQuestions\ProductQuestionBatchAnalyzer;
use App\Services\ProductQuestions\ProductQuestionDraftInput;
use App\Services\TradeManager\ProductQuestionSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class N8nProductQuestionWorkflowApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.n8n.internal_api_token' => 'test-n8n-token']);
    }

    public function test_reply_style_revision_invalidates_legacy_draft_input_hashes(): void
    {
        $question = $this->question($this->site(), 891, 'unanswered');
        $input = app(ProductQuestionDraftInput::class)->capture($question);
        $this->assertSame(N8nProductQuestionDraftService::REPLY_STYLE_VERSION, $input['snapshot']['workflow']['reply_style_version']);
        $legacySnapshot = $input['snapshot'];
        unset($legacySnapshot['workflow']['reply_style_version']);
        $legacyHash = hash('sha256', json_encode($legacySnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->assertNotSame($legacyHash, $input['hash']);
        $this->assertSame($input['hash'], app(ProductQuestionDraftInput::class)->capture($question)['hash']);
    }

    public function test_internal_api_requires_its_service_token(): void
    {
        $this->postJson('/api/internal/n8n/product-question-analysis/lease', [])
            ->assertUnauthorized();
    }

    public function test_work_and_analysis_tokens_cannot_cross_their_api_boundaries(): void
    {
        config([
            'services.n8n.work_internal_api_token' => 'work-token',
            'services.n8n.analysis_internal_api_token' => 'analysis-token',
        ]);

        $this->withToken('work-token')
            ->postJson('/api/internal/n8n/product-question-analysis/lease', [])
            ->assertUnauthorized();
        $this->withToken('analysis-token')
            ->postJson('/api/internal/n8n/draft-requests/not-found/start', [])
            ->assertUnauthorized();
    }

    public function test_internal_api_queries_the_normalized_dress_length_chart(): void
    {
        $this->withToken('test-n8n-token')
            ->getJson('/api/internal/n8n/reference/dress-lengths?hemline=Short%2FMini&size=2')
            ->assertOk()
            ->assertJsonPath('data.hemline_key', 'short_mini')
            ->assertJsonPath('data.size', '2')
            ->assertJsonPath('data.measurement', 'hollow_to_hem')
            ->assertJsonPath('data.value_cm', 82)
            ->assertJsonPath('data.value_in', 32.3)
            ->assertJsonPath('data.not_equivalent_to', 'shoulder_to_hem');
    }

    public function test_analysis_lease_returns_only_eligible_questions_for_the_site(): void
    {
        $site = $this->site();
        $first = $this->question($site, 101, 'unanswered');
        $reviewed = $this->question($site, 102, 'answered');
        ProductQuestionAnalysis::create($this->analysis($reviewed->id, 'confirmed', 'a'));

        $this->withToken('test-n8n-token')
            ->postJson('/api/internal/n8n/product-question-analysis/lease', [
                'site_key' => $site->site_key,
                'limit' => 10,
                'reply_status' => 'all',
            ])
            ->assertOk()
            ->assertJsonPath('workflow_key', 'analysis/qa-analysis-v1')
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.question_id', $first->id);
    }

    public function test_analysis_execution_is_audited_and_idempotent(): void
    {
        $question = $this->question($this->site(), 301, 'answered');
        $analysis = ProductQuestionAnalysis::create($this->analysis($question->id, 'candidate', 'b'));
        $this->mock(ProductQuestionBatchAnalyzer::class, function (MockInterface $mock) use ($analysis): void {
            $mock->shouldReceive('isConfigured')->once()->andReturnTrue();
            $mock->shouldReceive('analyzeResilient')->once()->andReturn([
                'results' => [[
                    'question_id' => $analysis->product_question_id,
                    'external_id' => 301,
                    'status' => 'completed',
                    'error' => null,
                ]],
                'usage' => ['total_tokens' => 10],
                'request_id' => 'analysis-request-1',
            ]);
        });
        $payload = [
            'workflow_key' => 'analysis/qa-analysis-v1',
            'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION,
            'execution_id' => 'execution-analysis-1',
        ];

        $this->withToken('test-n8n-token')
            ->postJson("/api/internal/n8n/product-questions/{$question->id}/analyze", $payload)
            ->assertOk()
            ->assertJsonPath('reused', false)
            ->assertJsonPath('result.analysis_id', $analysis->id);
        $this->withToken('test-n8n-token')
            ->postJson("/api/internal/n8n/product-questions/{$question->id}/analyze", $payload)
            ->assertOk()
            ->assertJsonPath('reused', true)
            ->assertJsonPath('result.analysis_id', $analysis->id);

        $this->assertSame(1, N8nWorkflowExecution::count());
        $this->assertDatabaseHas('n8n_workflow_executions', [
            'product_question_id' => $question->id,
            'execution_id' => 'execution-analysis-1',
            'status' => 'completed',
            'result_id' => $analysis->id,
        ]);
    }

    public function test_n8n_agent_contract_runs_context_facts_policies_review_and_save(): void
    {
        $site = $this->site();
        $question = $this->question($site, 501, 'unanswered');
        CommerceProduct::create([
            'commerce_site_id' => $site->id,
            'sn' => 'QA-501',
            'name' => 'Long Product Title That Must Not Be Repeated',
            'product_url' => 'https://dressafford.test/product.html',
            'product' => ['sn' => 'QA-501', 'name' => 'Long Product Title That Must Not Be Repeated', 'type' => 'dress'],
            'product_detail' => ['attributes' => ['field_silhouette' => ['A-Line']]],
            'images' => [],
            'options' => [],
            'payload_hash' => str_repeat('d', 64),
            'sync_status' => 'completed',
            'synced_at' => now(),
        ]);
        $article = KnowledgeArticle::create([
            'key' => 'qa_global_ask_pockets',
            'title' => 'Pocket facts',
            'knowledge_type' => 'policy',
            'status' => 'verified',
            'automation_tier' => 'draft_low_risk',
            'applicability' => 'Pocket questions',
            'required_facts' => ['product.attributes.pockets'],
            'policy_rules' => ['Use the current product fact.'],
            'decision_tree' => [],
            'reply_strategy' => [],
            'reply_templates' => [],
            'action_steps' => [],
            'prohibited_claims' => [],
            'escalation_rules' => [],
            'version' => 1,
        ]);
        $this->bindQuestionPolicy($article, 'ask_pockets');
        $addPockets = KnowledgeArticle::create([
            'key' => 'qa_global_request_add_pockets',
            'title' => 'Add pockets',
            'knowledge_type' => 'policy',
            'status' => 'verified',
            'automation_tier' => 'draft_low_risk',
            'applicability' => 'Pocket customization',
            'required_facts' => ['product.attributes.field_silhouette'],
            'policy_rules' => ['Use the current silhouette.'],
            'decision_tree' => [],
            'reply_strategy' => [],
            'reply_templates' => [],
            'action_steps' => [],
            'prohibited_claims' => [],
            'escalation_rules' => [],
            'version' => 1,
        ]);
        $this->bindQuestionPolicy($addPockets, 'request_add_pockets');
        $draftRequest = ProductQuestionDraftRequest::create([
            'request_id' => '019a-test-draft-request',
            'product_question_id' => $question->id,
            'workflow_key' => 'work/qa-draft-agent-v1',
            'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION,
            'status' => 'queued',
        ]);
        $headers = ['Authorization' => 'Bearer test-n8n-token'];
        $plan = [
            'intents' => ['ask_pockets'],
            'customer_language' => 'en',
            'country_code' => null,
            'event_date' => null,
            'requested_currency' => null,
            'requested_language' => null,
            'requires_private_reply' => false,
            'unmatched_requests' => [],
            'summary' => 'Pocket question',
        ];

        $this->postJson('/api/internal/n8n/draft-requests/019a-test-draft-request/start', [
            'execution_id' => 'n8n-agent-1',
            'workflow_key' => 'work/qa-draft-agent-v1',
            'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION,
        ], $headers)
            ->assertOk()
            ->assertJsonPath('context.external_question_id', 501)
            ->assertJsonPath('context.reply_style.warm_customer_service_voice', true)
            ->assertJsonPath('context.reply_style.natural_and_polished', true)
            ->assertJsonPath('context.reply_style.avoid_excessive_enthusiasm_and_exclamation_marks', true);
        $facts = $this->postJson('/api/internal/n8n/draft-requests/019a-test-draft-request/facts', [
            'plan' => $plan,
        ], $headers)->assertOk()->assertJsonPath('plan.intents.1', 'request_add_pockets')->json();
        $policies = $this->postJson('/api/internal/n8n/draft-requests/019a-test-draft-request/policies', [
            'intents' => ['ask_pockets'],
        ], $headers)->assertOk()->json('data');
        $this->assertContains($article->id, array_column($policies, 'id'));

        $this->postJson('/api/internal/n8n/draft-requests/019a-test-draft-request/complete', [
            'plan' => $plan,
            'facts' => $facts['facts'],
            'fact_sources' => $facts['sources'],
            'missing_facts' => $facts['missing'],
            'safety_flags' => $facts['safety_flags'],
            'recommended_visible' => $facts['recommended_visible'],
            'policies' => $policies,
            'review' => [
                'approved' => true,
                'must_block' => false,
                'final_answer_en' => 'We need to verify whether this item has pockets.',
                'final_answer_localized' => 'We need to verify whether this item has pockets.',
                'confidence' => 0.97,
                'safety_flags' => [],
            ],
            'usage' => ['planner' => ['total_tokens' => 10]],
        ], $headers)->assertOk()->assertJsonPath('status', 'generated');

        $draftRequest->refresh();
        $this->assertSame('completed', $draftRequest->status);
        $this->assertSame('unanswered', $question->fresh()->reply_status);
        $this->assertNull($question->fresh()->answer);
        $this->assertSame(
            'This dress does not come with pockets by default, but we’d be happy to add them for you at no extra charge. Simply write “Please add pockets” in the Order Notes section at checkout, and our tailors will take care of it.',
            $draftRequest->draft->answer_en,
        );
        $this->assertStringNotContainsString('QA-501', $draftRequest->draft->answer_en);
    }

    public function test_final_validation_replaces_unsupported_custom_size_timing_claims(): void
    {
        $site = $this->site();
        $question = $this->question($site, 502, 'unanswered');
        $question->update(['question' => 'Where do I enter my custom measurements?']);
        CommerceProduct::create([
            'commerce_site_id' => $site->id,
            'sn' => 'QA-502',
            'name' => 'Custom Dress',
            'product_url' => 'https://dressafford.test/custom.html',
            'product' => ['sn' => 'QA-502', 'name' => 'Custom Dress', 'type' => 'dress', 'customizable' => 1],
            'product_detail' => ['attributes' => []],
            'images' => [],
            'options' => ['editable_fields' => ['size'], 'sizes' => ['Custom Size']],
            'payload_hash' => str_repeat('e', 64),
            'sync_status' => 'completed',
            'synced_at' => now(),
        ]);
        $customSizePolicy = KnowledgeArticle::create([
            'key' => 'qa_global_request_custom_size',
            'title' => 'Custom size entry',
            'knowledge_type' => 'policy',
            'status' => 'verified',
            'automation_tier' => 'draft_low_risk',
            'applicability' => 'Measurement entry',
            'required_facts' => [],
            'policy_rules' => [],
            'decision_tree' => [],
            'reply_strategy' => [],
            'reply_templates' => [],
            'action_steps' => [],
            'prohibited_claims' => [],
            'escalation_rules' => [],
            'version' => 1,
        ]);
        $this->bindQuestionPolicy($customSizePolicy, 'request_custom_size');
        $request = ProductQuestionDraftRequest::create([
            'request_id' => '019a-custom-size-request',
            'product_question_id' => $question->id,
            'workflow_key' => 'work/qa-draft-agent-v1',
            'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION,
            'status' => 'running',
            'n8n_execution_id' => 'custom-size-1',
            'started_at' => now(),
        ]);
        $plan = [
            'intents' => ['request_custom_size'], 'customer_language' => 'en',
            'country_code' => null, 'event_date' => null, 'requested_currency' => null,
            'requested_language' => null, 'requires_private_reply' => false,
            'unmatched_requests' => [], 'summary' => 'Measurement entry',
        ];
        $resolved = app(N8nProductQuestionDraftService::class)
            ->resolveFacts($request, $plan);
        $this->assertSame('dressafford', data_get($resolved, 'facts.site.site_key'));
        $this->assertSame(1, data_get($resolved, 'facts.product.customizable'));

        $result = app(N8nProductQuestionDraftService::class)->complete($request, [
            'plan' => $plan,
            'facts' => $resolved['facts'],
            'fact_sources' => $resolved['sources'],
            'missing_facts' => $resolved['missing'],
            'safety_flags' => $resolved['safety_flags'],
            'recommended_visible' => true,
            'policies' => [['id' => KnowledgeArticle::firstOrFail()->id]],
            'review' => [
                'approved' => true,
                'must_block' => false,
                'final_answer_en' => 'Enter measurements and production takes 3–5 business days. Contact support.',
                'final_answer_localized' => null,
                'confidence' => 0.8,
                'safety_flags' => [],
            ],
        ]);

        $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
        $this->assertSame('generated', $draft->status);
        $this->assertSame('You can enter your measurements by opening the Size options and selecting Custom Size. Complete the measurement fields that appear, then continue with your order. For your privacy, please don’t post your measurements in this public Q&amp;A.', $draft->answer_en);
        $this->assertStringNotContainsString('business days', $draft->answer_en);
        $this->assertStringNotContainsString('support', strtolower($draft->answer_en));
    }

    public function test_final_validation_blocks_a_generic_contact_referral_not_required_by_policy(): void
    {
        $site = $this->site();
        $question = $this->question($site, 506, 'unanswered');
        $question->update(['question' => 'What does the back of this dress look like?']);
        $policy = KnowledgeArticle::create([
            'key' => 'qa_global_ask_guarantee',
            'title' => 'Image consistency',
            'knowledge_type' => 'policy',
            'status' => 'verified',
            'automation_tier' => 'draft_sensitive',
            'applicability' => 'Product image questions',
            'required_facts' => [],
            'policy_rules' => ['Use only supplied product facts.'],
            'decision_tree' => [],
            'reply_strategy' => [],
            'reply_templates' => [],
            'action_steps' => [],
            'prohibited_claims' => [],
            'escalation_rules' => [],
            'version' => 1,
        ]);
        $this->bindQuestionPolicy($policy, 'ask_guarantee');
        $request = ProductQuestionDraftRequest::create([
            'request_id' => '019a-generic-contact-request',
            'product_question_id' => $question->id,
            'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY,
            'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION,
            'status' => 'running',
            'n8n_execution_id' => 'generic-contact-1',
            'started_at' => now(),
        ]);
        $service = app(N8nProductQuestionDraftService::class);
        $plan = ['intents' => ['ask_guarantee'], 'customer_language' => 'en'];
        $resolved = $service->resolveFacts($request, $plan);
        $resolved['facts']['product']['name'] = 'Blue Dress';

        $result = $service->complete($request, [
            'plan' => $plan,
            'facts' => $resolved['facts'],
            'fact_sources' => $resolved['sources'],
            'missing_facts' => $resolved['missing'],
            'safety_flags' => $resolved['safety_flags'],
            'recommended_visible' => true,
            'policies' => [['id' => $policy->id, 'policy_rules' => $policy->policy_rules]],
            'review' => [
                'approved' => true,
                'must_block' => false,
                'final_answer_en' => 'The Blue Dress uses a zipper closure. For a closer look, please contact us at support@example.com.',
                'final_answer_localized' => null,
                'confidence' => 0.9,
                'safety_flags' => [],
            ],
        ]);

        $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
        $this->assertSame('blocked', $draft->status);
        $this->assertContains(
            'The answer adds a generic contact referral that is not required by the selected policy.',
            $draft->safety_flags,
        );
        $this->assertStringNotContainsString('Blue Dress', $draft->answer_en);
    }

    public function test_final_validation_allows_configured_support_email_when_verified_policy_requires_it(): void
    {
        $site = $this->site();
        $site->update(['customer_service_email' => 'support@dressafford.test']);
        $question = $this->question($site, 508, 'unanswered');
        $question->update(['question' => 'Can I cancel after production starts?']);
        $policy = KnowledgeArticle::create([
            'key' => 'qa_dressafford_ask_cancellation_policy',
            'title' => 'Cancellation policy',
            'knowledge_type' => 'policy',
            'status' => 'verified',
            'site_key' => 'dressafford',
            'automation_tier' => 'draft_sensitive',
            'applicability' => 'Whole-order cancellation questions',
            'required_facts' => [],
            'policy_rules' => ['Submit the request through {{ site.customer_service_email }}.'],
            'decision_tree' => [],
            'reply_strategy' => [],
            'reply_templates' => [],
            'action_steps' => [],
            'prohibited_claims' => [],
            'escalation_rules' => [],
            'version' => 1,
        ]);
        $this->bindQuestionPolicy($policy, 'ask_cancellation_policy');
        $this->candidateWorkflow();
        $request = ProductQuestionDraftRequest::create([
            'request_id' => '019a-policy-contact-request',
            'product_question_id' => $question->id,
            'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY,
            'workflow_version' => '1.2.0',
            'status' => 'running',
            'n8n_execution_id' => 'policy-contact-1',
            'started_at' => now(),
        ]);

        $result = app(N8nProductQuestionDraftService::class)->complete($request, [
            'plan' => ['intents' => ['ask_cancellation_policy'], 'customer_language' => 'en'],
            'facts' => ['site' => ['customer_service_email' => 'support@dressafford.test']],
            'fact_sources' => [],
            'missing_facts' => [],
            'safety_flags' => [],
            'recommended_visible' => true,
            'policies' => [['id' => $policy->id, 'intent' => 'ask_cancellation_policy', 'policy_rules' => $policy->policy_rules]],
            'review' => [
                'approved' => true,
                'must_block' => false,
                'covered_intents' => ['ask_cancellation_policy'],
                'final_answer_en' => 'Please email support@dressafford.test with your order number and cancellation reason.',
                'confidence' => 0.9,
                'safety_flags' => [],
            ],
        ]);

        $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
        $this->assertSame('generated', $draft->status);
        $this->assertSame('Please email <a href="mailto:support@dressafford.test">support@dressafford.test</a> with your order number and cancellation reason.', $draft->answer_en);
    }

    public function test_verified_policy_generates_a_stable_answer_for_post_production_cancellation_question(): void
    {
        $site = $this->site();
        $site->update([
            'public_base_url' => 'https://www.dressafford.test',
            'customer_service_email' => 'support@dressafford.test',
        ]);
        $question = $this->question($site, 509, 'unanswered');
        $question->update(['question' => 'Can I cancel after production starts?']);
        $policy = KnowledgeArticle::create([
            'key' => 'qa_dressafford_ask_cancellation_policy',
            'title' => 'Cancellation policy',
            'knowledge_type' => 'policy',
            'status' => 'verified',
            'site_key' => 'dressafford',
            'automation_tier' => 'draft_sensitive',
            'applicability' => 'Whole-order cancellation questions',
            'required_facts' => [],
            'policy_rules' => [
                'Use the factory-confirmed actual production start time.',
                'Submit the request through {{ site.customer_service_email }}.',
            ],
            'decision_tree' => [],
            'reply_strategy' => [],
            'reply_templates' => [],
            'action_steps' => [],
            'prohibited_claims' => [],
            'escalation_rules' => [],
            'version' => 1,
        ]);
        $this->bindQuestionPolicy($policy, 'ask_cancellation_policy');
        $this->candidateWorkflow();
        $request = ProductQuestionDraftRequest::create([
            'request_id' => '019a-policy-cancellation-request',
            'product_question_id' => $question->id,
            'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY,
            'workflow_version' => '1.2.0',
            'status' => 'running',
            'n8n_execution_id' => 'policy-cancellation-1',
            'started_at' => now(),
        ]);

        $result = app(N8nProductQuestionDraftService::class)->complete($request, [
            'plan' => ['intents' => ['ask_cancellation_policy'], 'customer_language' => 'en'],
            'facts' => ['site' => [
                'public_base_url' => 'https://www.dressafford.test',
                'customer_service_email' => 'support@dressafford.test',
            ]],
            'fact_sources' => [],
            'missing_facts' => [],
            'safety_flags' => [],
            'recommended_visible' => true,
            'policies' => [['id' => $policy->id, 'intent' => 'ask_cancellation_policy', 'policy_rules' => $policy->policy_rules]],
            'review' => [
                'approved' => false,
                'must_block' => true,
                'covered_intents' => ['ask_cancellation_policy'],
                'final_answer_en' => 'A reviewer-generated answer that should not be retained.',
                'confidence' => 0.9,
                'safety_flags' => ['no_meaningful_localization_applied'],
            ],
        ]);

        $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
        $this->assertSame('generated', $draft->status);
        $this->assertStringContainsString('actual production start time confirmed with the factory', $draft->answer_en);
        $this->assertStringContainsString('https://www.dressafford.test/article/cancellation-policy.html', $draft->answer_en);
        $this->assertStringContainsString('support@dressafford.test', $draft->answer_en);
        $this->assertStringContainsString('bank timing depends on your card issuer', $draft->answer_en);
        $this->assertNotContains('no_meaningful_localization_applied', $draft->safety_flags);
    }

    public function test_unmatched_request_is_returned_as_a_blocking_draft_instead_of_a_workflow_error(): void
    {
        $site = $this->site();
        $question = $this->question($site, 507, 'unanswered');
        $question->update(['question' => 'Can you provide a video of the back?']);
        $request = ProductQuestionDraftRequest::create([
            'request_id' => '019a-unmatched-request',
            'product_question_id' => $question->id,
            'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY,
            'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION,
            'status' => 'running',
            'n8n_execution_id' => 'unmatched-1',
            'started_at' => now(),
        ]);

        $resolved = app(N8nProductQuestionDraftService::class)->resolveFacts($request, [
            'intents' => [],
            'customer_language' => 'en',
            'unmatched_requests' => ['Can you provide a video of the back?'],
        ]);

        $this->assertSame([], $resolved['plan']['intents']);
        $this->assertFalse($resolved['recommended_visible']);
        $this->assertContains('unsupported_request:Can you provide a video of the back?', $resolved['missing']);

        $this->withToken('test-n8n-token')
            ->postJson('/api/internal/n8n/draft-requests/019a-unmatched-request/policies', ['intents' => []])
            ->assertOk()
            ->assertExactJson(['data' => []]);

        $result = app(N8nProductQuestionDraftService::class)->complete($request, [
            'plan' => $resolved['plan'],
            'facts' => $resolved['facts'],
            'fact_sources' => $resolved['sources'],
            'missing_facts' => $resolved['missing'],
            'safety_flags' => $resolved['safety_flags'],
            'recommended_visible' => false,
            'policies' => [],
            'review' => [
                'approved' => false,
                'must_block' => true,
                'final_answer_en' => 'A back-view video is not available in the supplied product details.',
                'final_answer_localized' => null,
                'confidence' => 0.8,
                'safety_flags' => [],
            ],
        ]);

        $this->assertSame('blocked', ProductQuestionDraft::findOrFail($result['draft_id'])->status);
    }

    public function test_color_customization_question_is_not_treated_as_custom_length(): void
    {
        $site = $this->site();
        $question = $this->question($site, 503, 'unanswered');
        $question->update([
            'question' => 'Kann man das Spitzenkleid auch in der Farbe dunkelgrün oder königsblau anfertigen lassen?',
        ]);
        CommerceProduct::create([
            'commerce_site_id' => $site->id,
            'sn' => 'QA-503',
            'name' => 'Lace Dress',
            'product_url' => 'https://dressafford.test/lace.html',
            'product' => ['sn' => 'QA-503', 'name' => 'Lace Dress', 'type' => 'dress', 'customizable' => 1],
            'product_detail' => ['attributes' => []],
            'images' => [],
            'options' => ['colors' => ['Dark Green', 'Royal Blue']],
            'payload_hash' => str_repeat('f', 64),
            'sync_status' => 'completed',
            'synced_at' => now(),
        ]);
        foreach (['request_custom_color', 'request_custom_length'] as $intent) {
            $policy = KnowledgeArticle::create([
                'key' => 'qa_global_'.$intent,
                'title' => $intent,
                'knowledge_type' => 'policy',
                'status' => 'verified',
                'automation_tier' => 'draft_low_risk',
                'applicability' => 'Customization',
                'required_facts' => [],
                'policy_rules' => [],
                'decision_tree' => [],
                'reply_strategy' => [],
                'reply_templates' => [],
                'action_steps' => [],
                'prohibited_claims' => [],
                'escalation_rules' => [],
                'version' => 1,
            ]);
            $this->bindQuestionPolicy($policy, $intent);
        }
        $request = ProductQuestionDraftRequest::create([
            'request_id' => '019a-custom-color-request',
            'product_question_id' => $question->id,
            'workflow_key' => 'work/qa-draft-agent-v1',
            'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION,
            'status' => 'running',
            'n8n_execution_id' => 'custom-color-1',
            'started_at' => now(),
        ]);

        $resolved = app(N8nProductQuestionDraftService::class)
            ->resolveFacts($request, [
                'intents' => ['request_custom_length'],
                'customer_language' => 'de',
            ]);

        $this->assertSame(['request_custom_color'], $resolved['plan']['intents']);
        $this->assertSame('de', $resolved['plan']['customer_language']);
        $this->assertSame(['Dark Green', 'Royal Blue'], data_get($resolved, 'facts.product.colors'));
        $this->assertNotContains('current_product_snapshot', $resolved['missing']);
    }

    public function test_order_status_question_never_sends_private_order_facts_to_ai(): void
    {
        $site = $this->site();
        $question = $this->question($site, 504, 'unanswered');
        $question->update(['question' => 'Where is my order DA12345678?']);
        $orderStatusPolicy = KnowledgeArticle::create([
            'key' => 'qa_global_ask_order_status',
            'title' => 'Order status',
            'knowledge_type' => 'policy',
            'status' => 'verified',
            'automation_tier' => 'draft_sensitive',
            'applicability' => 'Existing orders',
            'required_facts' => [],
            'policy_rules' => [],
            'decision_tree' => [],
            'reply_strategy' => [],
            'reply_templates' => [],
            'action_steps' => [],
            'prohibited_claims' => [],
            'escalation_rules' => [],
            'version' => 1,
        ]);
        $this->bindQuestionPolicy($orderStatusPolicy, 'ask_order_status');
        $request = ProductQuestionDraftRequest::create([
            'request_id' => '019a-order-status-request',
            'product_question_id' => $question->id,
            'workflow_key' => 'work/qa-draft-agent-v1',
            'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION,
            'status' => 'running',
            'n8n_execution_id' => 'order-status-1',
            'started_at' => now(),
        ]);
        $service = app(N8nProductQuestionDraftService::class);
        $plan = ['intents' => ['ask_order_status'], 'customer_language' => 'en', 'requires_private_reply' => true];
        $resolved = $service->resolveFacts($request, $plan);

        $this->assertFalse($resolved['recommended_visible']);
        $this->assertContains('private_order_lookup', $resolved['missing']);
        $this->assertArrayNotHasKey('order', $resolved['facts']);

        $result = $service->complete($request, [
            'plan' => $plan,
            'facts' => $resolved['facts'],
            'fact_sources' => $resolved['sources'],
            'missing_facts' => $resolved['missing'],
            'safety_flags' => $resolved['safety_flags'],
            'recommended_visible' => $resolved['recommended_visible'],
            'policies' => [['id' => KnowledgeArticle::firstOrFail()->id]],
            'review' => [
                'approved' => true,
                'must_block' => false,
                'final_answer_en' => 'Your order is in production.',
                'final_answer_localized' => null,
                'confidence' => 0.9,
                'safety_flags' => [],
            ],
        ]);

        $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
        $this->assertSame('blocked', $draft->status);
        $this->assertFalse($draft->recommended_visible);
        $this->assertContains('private_order_lookup', $draft->missing_facts);
    }

    public function test_petite_size_question_uses_standard_us_size_and_custom_size_policy(): void
    {
        $site = $this->site();
        $question = $this->question($site, 505, 'unanswered');
        $question->update(['question' => 'I’m looking for wedding dress for petite size 4']);
        CommerceProduct::create([
            'commerce_site_id' => $site->id,
            'sn' => 'QA-505',
            'name' => 'Wedding Dress Title That Should Not Be Repeated',
            'product_url' => 'https://dressafford.test/petite.html',
            'product' => ['sn' => 'QA-505', 'name' => 'Wedding Dress Title That Should Not Be Repeated', 'type' => 'dress', 'customizable' => 1],
            'product_detail' => ['attributes' => []],
            'images' => [],
            'options' => [
                'sizes' => ['2', '4', '6'],
                'size_chart' => ['4' => ['bust' => '33.5', 'waist' => '26.5', 'hips' => '36.75', 'hollow_to_floor' => '58']],
            ],
            'payload_hash' => str_repeat('9', 64),
            'sync_status' => 'completed',
            'synced_at' => now(),
        ]);
        $articles = collect(['ask_size_recommendation', 'request_custom_size'])->map(function (string $intent): KnowledgeArticle {
            $article = KnowledgeArticle::create([
                'key' => 'qa_global_'.$intent,
                'title' => $intent,
                'knowledge_type' => 'policy',
                'status' => 'verified',
                'automation_tier' => 'draft_low_risk',
                'applicability' => 'Size guidance',
                'required_facts' => [],
                'policy_rules' => [],
                'decision_tree' => [],
                'reply_strategy' => [],
                'reply_templates' => [],
                'action_steps' => [],
                'prohibited_claims' => [],
                'escalation_rules' => [],
                'version' => 1,
            ]);

            return $this->bindQuestionPolicy($article, $intent);
        });
        $request = ProductQuestionDraftRequest::create([
            'request_id' => '019a-petite-size-request',
            'product_question_id' => $question->id,
            'workflow_key' => 'work/qa-draft-agent-v1',
            'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION,
            'status' => 'running',
            'n8n_execution_id' => 'petite-size-1',
            'started_at' => now(),
        ]);
        $service = app(N8nProductQuestionDraftService::class);
        $plan = ['intents' => ['ask_plus_size'], 'customer_language' => 'en'];
        $resolved = $service->resolveFacts($request, $plan);

        $this->assertSame(['ask_size_recommendation', 'request_custom_size'], $resolved['plan']['intents']);
        $this->assertSame(['2', '4', '6'], data_get($resolved, 'facts.product.sizes'));
        $this->assertTrue(data_get($resolved, 'facts.product.custom_size_input_available'));

        $result = $service->complete($request, [
            'plan' => $plan,
            'facts' => $resolved['facts'],
            'fact_sources' => $resolved['sources'],
            'missing_facts' => $resolved['missing'],
            'safety_flags' => $resolved['safety_flags'],
            'recommended_visible' => true,
            'policies' => $articles->map(fn (KnowledgeArticle $article): array => ['id' => $article->id])->all(),
            'review' => [
                'approved' => true,
                'must_block' => false,
                'final_answer_en' => 'Size 4 should fit you perfectly.',
                'final_answer_localized' => null,
                'confidence' => 0.9,
                'safety_flags' => [],
            ],
        ]);

        $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
        $this->assertSame('generated', $draft->status);
        $this->assertSame(
            'While we don’t offer a separate petite Size 4, this dress is available in standard US Size 4. We recommend comparing your bust, waist, hips, and hollow-to-floor measurements with our Size Chart. If you’d prefer a closer fit for petite proportions, you’re welcome to choose Custom Size and enter your exact measurements. Please note that custom-size dresses cannot be returned or exchanged.',
            $draft->answer_en,
        );
        $this->assertStringNotContainsString('QA-505', $draft->answer_en);
        $this->assertStringNotContainsString('Wedding Dress Title', $draft->answer_en);
    }

    public function test_lining_and_length_question_uses_current_product_and_verified_hollow_to_hem_chart(): void
    {
        $site = $this->site();
        $question = $this->question($site, 889, 'unanswered');
        $question->update([
            'sn' => '356469',
            'question' => 'Is this dress lined. What is the length from shoulder to hem in a size 2.',
        ]);
        CommerceProduct::create([
            'commerce_site_id' => $site->id,
            'sn' => '356469',
            'name' => 'Product Title That Should Not Be Repeated',
            'product_url' => 'https://dressafford.test/product.html',
            'product' => ['sn' => '356469', 'name' => 'Product Title That Should Not Be Repeated', 'type' => 'dress'],
            'product_detail' => ['attributes' => [
                'field_fullylined' => 'Yes',
                'field_hemlinetrain' => ['Short/Mini'],
            ]],
            'images' => [],
            'options' => ['sizes' => ['2', '4']],
            'payload_hash' => str_repeat('8', 64),
            'sync_status' => 'completed',
            'synced_at' => now(),
        ]);
        $request = ProductQuestionDraftRequest::create([
            'request_id' => '019a-dress-length-request',
            'product_question_id' => $question->id,
            'workflow_key' => 'work/qa-draft-agent-v1',
            'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION,
            'status' => 'running',
            'n8n_execution_id' => 'dress-length-1',
            'started_at' => now(),
        ]);
        $service = app(N8nProductQuestionDraftService::class);
        $plan = [
            'intents' => [
                'ask_lining' => 'Customer asks whether the dress is lined.',
                'ask_dress_length' => 'Customer asks for the shoulder-to-hem length in size 2.',
            ],
            'customer_language' => 'en',
        ];
        $resolved = $service->resolveFacts($request, $plan);
        $plan = $resolved['plan'];

        $this->assertSame(['ask_lining', 'ask_dress_length'], $plan['intents']);
        $this->assertSame(82, data_get($resolved, 'facts.product.dress_length.value_cm'));
        $this->assertSame(32.3, data_get($resolved, 'facts.product.dress_length.value_in'));
        $this->assertSame('hollow_to_hem', data_get($resolved, 'facts.product.dress_length.measurement'));
        $this->assertSame('Yes', data_get($resolved, 'facts.product.attributes.field_fullylined'));
        $this->assertSame([], $resolved['missing']);

        $articles = KnowledgeArticle::query()
            ->whereIn('key', ['qa_global_ask_lining', 'qa_global_ask_dress_length'])
            ->get();
        $result = $service->complete($request, [
            'plan' => $plan,
            'facts' => $resolved['facts'],
            'fact_sources' => $resolved['sources'],
            'missing_facts' => $resolved['missing'],
            'safety_flags' => $resolved['safety_flags'],
            'recommended_visible' => true,
            'policies' => $articles->map(fn (KnowledgeArticle $article): array => ['id' => $article->id])->all(),
            'review' => [
                'approved' => true,
                'must_block' => false,
                'final_answer_en' => 'It is 82 cm from the shoulder.',
                'final_answer_localized' => null,
                'confidence' => 0.9,
                'safety_flags' => [],
            ],
        ]);

        $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
        $this->assertSame('generated', $draft->status);
        $this->assertSame(
            'Yes, this dress is fully lined. For standard US Size 2, the Short/Mini hollow-to-hem measurement is approximately 82 cm (32.3 in). Just a quick note: this is measured from the hollow at the center base of the neck rather than from the shoulder.',
            $draft->answer_en,
        );
        $this->assertStringNotContainsString('356469', $draft->answer_en);
        $this->assertStringNotContainsString('Product Title', $draft->answer_en);
    }

    public function test_failed_draft_request_truncates_an_oversized_workflow_error(): void
    {
        $question = $this->question($this->site(), 890, 'unanswered');
        ProductQuestionDraftRequest::create([
            'request_id' => '019a-oversized-error-request',
            'product_question_id' => $question->id,
            'workflow_key' => 'work/qa-draft-agent-v1',
            'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION,
            'status' => 'running',
            'n8n_execution_id' => 'oversized-error-1',
            'started_at' => now(),
        ]);

        $this->postJson('/api/internal/n8n/draft-requests/019a-oversized-error-request/fail', [
            'error_message' => str_repeat('x', 6000),
        ], ['Authorization' => 'Bearer test-n8n-token'])
            ->assertOk()
            ->assertJsonPath('status', 'failed');

        $request = ProductQuestionDraftRequest::where('request_id', '019a-oversized-error-request')->firstOrFail();
        $this->assertSame('failed', $request->status);
        $this->assertSame(5000, mb_strlen($request->error_message));
    }

    public function test_v1_2_sanitizes_product_identity_and_blocks_unsupported_follow_up_actions(): void
    {
        $site = $this->site();
        $question = $this->question($site, 901, 'unanswered');
        $question->update(['question' => 'Is this item in stock now?']);
        $this->candidateWorkflow();
        $request = ProductQuestionDraftRequest::create([
            'request_id' => '019a-v12-action-guard',
            'product_question_id' => $question->id,
            'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY,
            'workflow_version' => '1.2.0',
            'status' => 'running',
            'n8n_execution_id' => 'v12-action-guard',
            'started_at' => now(),
        ]);

        $result = app(N8nProductQuestionDraftService::class)->complete($request, [
            'plan' => ['intents' => ['ask_in_stock'], 'customer_language' => 'en'],
            'facts' => ['product' => [
                'name' => 'Replay Dress',
                'stock_specs' => [['size' => '8', 'status' => 'in_stock']],
            ]],
            'fact_sources' => [],
            'missing_facts' => [],
            'safety_flags' => [],
            'recommended_visible' => true,
            'policies' => [],
            'review' => [
                'approved' => true,
                'must_block' => false,
                'covered_intents' => ['ask_in_stock'],
                'final_answer_en' => 'Replay Dress (QA-901) is in stock. Our team will follow up with you.',
                'confidence' => 0.9,
                'safety_flags' => [],
            ],
        ]);

        $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
        $this->assertSame('generated', $draft->status);
        $this->assertStringNotContainsString('Replay Dress', $draft->answer_en);
        $this->assertStringNotContainsString('QA-901', $draft->answer_en);
        $this->assertStringNotContainsString('follow up', $draft->answer_en);
    }

    public function test_standard_size_option_does_not_require_inventory_but_explicit_stock_still_does(): void
    {
        $site = $this->site();
        $this->candidateWorkflow();
        $checks = array_fill_keys(['factual_accuracy', 'relevance', 'actionable_guidance', 'natural_tone', 'decision_risks', 'intent_coverage', 'language_equivalence'], true);
        foreach (['option', 'stock'] as $index => $scenario) {
            $question = $this->question($site, 1907 + $index, 'unanswered');
            $question->update(['question' => $scenario === 'option' ? 'Is size 2 available?' : 'Is size 2 in stock?']);
            $request = ProductQuestionDraftRequest::create([
                'request_id' => 'size-availability-'.$scenario, 'product_question_id' => $question->id,
                'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY, 'workflow_version' => '1.2.0',
                'status' => 'running', 'n8n_execution_id' => 'size-availability-'.$scenario, 'started_at' => now(),
            ]);
            $intent = $scenario === 'option' ? 'ask_product_details' : 'ask_in_stock';
            $result = app(N8nProductQuestionDraftService::class)->complete($request, [
                'plan' => ['intents' => ['ask_in_stock'], 'customer_language' => 'en'],
                'facts' => ['product' => ['sizes' => ['2'], 'stock_specs' => []]],
                'recommended_visible' => true,
                'review' => [
                    'approved' => true, 'must_block' => false, 'covered_intents' => [$intent],
                    'final_answer_en' => 'Size 2 is offered in the size selector.', 'quality_checks' => $checks,
                    'decision_plan' => ['version' => 'customer-decision-v1', 'customer_goal' => 'Check size availability',
                        'service_strategy' => ['response_mode' => 'answer', 'recommended_visible' => true],
                        'answer_units' => [['essential_unknowns' => []]],
                    ],
                ],
            ]);
            $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
            $this->assertSame([$intent], $draft->intents, $scenario);
            $this->assertSame($scenario === 'option' ? 'generated' : 'blocked', $draft->status, $scenario);
            if ($scenario === 'stock') {
                $this->assertContains('missing_current_stock_fact', $draft->safety_flags);
            } else {
                $this->assertSame([], $draft->safety_flags);
            }
        }
    }

    public function test_individual_consultation_uses_verified_email_without_enabling_public_display_or_bypassing_other_guards(): void
    {
        $site = $this->site();
        $site->update(['customer_service_email' => 'support@dressafford.test']);
        $question = $this->question($site, 904, 'unanswered');
        $question->update(['question' => 'Is this dress able to altered?']);
        $this->candidateWorkflow();
        $checks = array_fill_keys(['factual_accuracy', 'relevance', 'actionable_guidance', 'natural_tone', 'decision_risks', 'intent_coverage', 'language_equivalence'], true);
        foreach (['valid', 'wrong_email', 'missing_context', 'private_order', 'essential_evidence', 'specific_alteration', 'unsupported_promise'] as $scenario) {
            $request = ProductQuestionDraftRequest::create([
                'request_id' => 'consultation-'.$scenario, 'product_question_id' => $question->id,
                'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY, 'workflow_version' => '1.2.0',
                'status' => 'running', 'n8n_execution_id' => 'consultation-'.$scenario, 'started_at' => now(),
            ]);
            $email = $scenario === 'wrong_email' ? 'other@example.test' : $site->customer_service_email;
            $intents = match ($scenario) {
                'private_order' => ['request_other_customization', 'ask_order_status'],
                'specific_alteration' => ['request_add_sleeves'],
                default => ['request_other_customization'],
            };
            $answer = 'Please email '.$email.' with the alteration you have in mind and whether it is before ordering or after delivery.';
            if ($scenario === 'unsupported_promise') {
                $answer .= ' Our team will check and get back to you.';
            }
            $result = app(N8nProductQuestionDraftService::class)->complete($request, [
                'plan' => ['intents' => $intents, 'customer_language' => 'en'],
                'facts' => ['site' => ['customer_service_email' => $site->customer_service_email]],
                'recommended_visible' => true,
                'review' => [
                    'approved' => true, 'must_block' => false, 'covered_intents' => $intents,
                    'final_answer_en' => $answer, 'quality_checks' => $checks,
                    'decision_plan' => [
                        'version' => 'customer-decision-v1', 'customer_goal' => 'Discuss an individual alteration',
                        'service_strategy' => ['public_value' => 'individual_case', 'recommended_visible' => false,
                            'can_resolve_in_one_reply' => false, 'response_mode' => 'email_handoff',
                            'reason' => 'The customer has not specified the alteration.', 'contact_email' => $email,
                            'email_context' => $scenario === 'missing_context' ? [] : ['Requested change', 'Before ordering or after delivery']],
                        'answer_units' => [['essential_unknowns' => $scenario === 'essential_evidence' ? ['Unverified design capability'] : []]],
                    ],
                ],
            ]);
            $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
            $this->assertFalse($draft->recommended_visible, $scenario);
            $this->assertSame($scenario === 'valid' ? 'generated' : 'blocked', $draft->status, $scenario);
        }
    }

    public function test_decision_workflow_preserves_reviewed_prose_and_never_overrides_quality_rejection(): void
    {
        $site = $this->site();
        $question = $this->question($site, 903, 'unanswered');
        $question->update(['question' => 'Is size 8 in stock?']);
        $this->candidateWorkflow();
        $answer = "Yes, size 8 is currently in stock.\n\nYou can choose it from the size options.";
        $checks = array_fill_keys(['factual_accuracy', 'relevance', 'actionable_guidance', 'natural_tone', 'decision_risks', 'intent_coverage', 'language_equivalence'], true);
        foreach (['accepted', 'relevance_failed', 'decision_risks_failed', 'intent_coverage_failed', 'factual_accuracy_failed', 'missing_checks', 'review_rejected', 'unknown_evidence', 'unsupported_action'] as $index => $scenario) {
            $request = ProductQuestionDraftRequest::create([
                'request_id' => 'decision-quality-'.$index,
                'product_question_id' => $question->id,
                'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY,
                'workflow_version' => '1.2.0',
                'status' => 'running',
                'n8n_execution_id' => 'decision-quality-'.$index,
                'started_at' => now(),
            ]);
            $reviewedAnswer = $scenario === 'unsupported_action' ? $answer.' Our team will check and get back to you.' : $answer;
            $result = app(N8nProductQuestionDraftService::class)->complete($request, [
                'plan' => ['intents' => ['ask_in_stock'], 'customer_language' => 'en'],
                'facts' => ['product' => ['stock_specs' => [['size' => '8', 'status' => 'in_stock']]]],
                'recommended_visible' => true,
                'review' => [
                    'approved' => $scenario !== 'review_rejected',
                    'must_block' => false,
                    'covered_intents' => ['ask_in_stock'],
                    'final_answer_en' => $reviewedAnswer,
                    'quality_checks' => match ($scenario) {
                        'relevance_failed' => [...$checks, 'relevance' => false],
                        'decision_risks_failed' => [...$checks, 'decision_risks' => false],
                        'intent_coverage_failed' => [...$checks, 'intent_coverage' => false],
                        'factual_accuracy_failed' => [...$checks, 'factual_accuracy' => false],
                        'missing_checks' => [],
                        default => $checks,
                    },
                    'decision_plan' => ['version' => 'customer-decision-v1', 'customer_goal' => 'Choose a stock size', 'answer_units' => [
                        ['essential_unknowns' => $scenario === 'unknown_evidence' ? ['Live availability needs verification'] : []],
                    ]],
                ],
            ]);
            $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
            $this->assertSame(str_replace("\n\n", '<br><br>', $reviewedAnswer), $draft->answer_en, $scenario);
            $this->assertSame($scenario === 'accepted' ? 'generated' : 'blocked', $draft->status, $scenario);
        }
    }

    public function test_v1_2_blocks_a_draft_when_any_planned_intent_is_uncovered(): void
    {
        $site = $this->site();
        $question = $this->question($site, 902, 'unanswered');
        $question->update(['question' => 'Does it have pockets and can it arrive in France before June 1?']);
        $this->candidateWorkflow();
        $request = ProductQuestionDraftRequest::create([
            'request_id' => '019a-v12-coverage-guard',
            'product_question_id' => $question->id,
            'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY,
            'workflow_version' => '1.2.0',
            'status' => 'running',
            'n8n_execution_id' => 'v12-coverage-guard',
            'started_at' => now(),
        ]);

        $result = app(N8nProductQuestionDraftService::class)->complete($request, [
            'plan' => [
                'intents' => ['ask_pockets', 'request_add_pockets', 'ask_delivery_time'],
                'customer_language' => 'en',
                'country_code' => 'FR',
            ],
            'facts' => ['product' => ['type' => 'dress'], 'eta' => ['estimated_arrival_max' => '2026-05-20']],
            'fact_sources' => [],
            'missing_facts' => [],
            'safety_flags' => [],
            'recommended_visible' => true,
            'policies' => [],
            'review' => [
                'approved' => true,
                'must_block' => false,
                'covered_intents' => ['ask_pockets', 'request_add_pockets'],
                'final_answer_en' => 'This dress does not include pockets, but they can be added.',
                'confidence' => 0.9,
                'safety_flags' => [],
            ],
        ]);

        $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
        $this->assertSame('blocked', $draft->status);
        $this->assertContains('The final answer does not cover every planned intent.', $draft->safety_flags);
    }

    public function test_replay_fixture_overrides_product_and_live_facts_without_external_calls(): void
    {
        $site = $this->site();
        $question = $this->question($site, 903, 'unanswered');
        $question->update([
            'name' => '__CSI_N8N_REPLAY__',
            'email' => 'fixture-run@replay.invalid',
            'question' => 'Can pockets be added and will it arrive in France before June 1?',
            'raw_payload' => ['_replay' => ['fixture' => [
                'product' => ['attributes' => ['field_silhouette' => ['Mermaid/Trumpet']]],
                'facts' => ['site' => ['customer_service_email' => null], 'eta' => ['estimated_arrival_max' => '2026-05-20']],
            ]]],
        ]);
        CommerceProduct::create([
            'commerce_site_id' => $site->id,
            'sn' => 'QA-903',
            'name' => 'Base Dress',
            'product' => ['sn' => 'QA-903', 'name' => 'Base Dress', 'type' => 'dress'],
            'product_detail' => ['attributes' => ['field_silhouette' => ['A-Line']]],
            'images' => [],
            'options' => [],
            'payload_hash' => str_repeat('7', 64),
            'sync_status' => 'completed',
            'synced_at' => now(),
        ]);
        $this->candidateWorkflow();
        $request = ProductQuestionDraftRequest::create([
            'request_id' => '019a-v12-replay-fixture',
            'product_question_id' => $question->id,
            'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY,
            'workflow_version' => '1.2.0',
            'status' => 'running',
            'n8n_execution_id' => 'v12-replay-fixture',
            'started_at' => now(),
        ]);

        $resolved = app(N8nProductQuestionDraftService::class)->resolveFacts($request, [
            'intents' => ['request_add_pockets', 'ask_delivery_time'],
            'customer_language' => 'en',
            'country_code' => 'FR',
        ]);

        $this->assertSame(['Mermaid/Trumpet'], data_get($resolved, 'facts.product.attributes.field_silhouette'));
        $this->assertSame('2026-05-20', data_get($resolved, 'facts.eta.estimated_arrival_max'));
        $this->assertNull(data_get($resolved, 'facts.site.customer_service_email'));
        $this->assertSame('2027-06-01', data_get($resolved, 'plan.event_date'));
        $this->assertContains('product-question-draft-replay-suite', array_column($resolved['sources'], 'source'));
    }

    private function site(): CommerceSite
    {
        return CommerceSite::create([
            'name' => 'DressAfford',
            'site_key' => 'dressafford',
            'admin_api_url' => 'https://dressafford.test/api/admin',
            'api_token' => 'secret',
            'enabled' => true,
        ]);
    }

    private function candidateWorkflow(): AiWorkflow
    {
        return AiWorkflow::query()->firstOrCreate(
            ['workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY, 'workflow_version' => '1.2.0'],
            [
                'status' => 'evaluating',
                'prompt_version' => 'n8n-qa-draft-agent-v4',
                'allowed_fact_keys' => [],
                'allowed_actions' => [],
            ],
        );
    }

    private function bindQuestionPolicy(KnowledgeArticle $article, string $intent): KnowledgeArticle
    {
        $article->bindings()->create([
            'consumer' => 'product_question',
            'intent_key' => $intent,
            'usage' => 'draft',
        ]);

        return $article;
    }

    private function question(CommerceSite $site, int $externalId, string $replyStatus)
    {
        return app(ProductQuestionSyncService::class)->storeQuestion($site, [
            'id' => $externalId,
            'sn' => 'QA-'.$externalId,
            'question' => 'Does this item have pockets?',
            'answer' => $replyStatus === 'answered' ? 'Yes.' : null,
            'reply_status' => $replyStatus,
            'visible' => true,
            'status' => 1,
            'created_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
        ]);
    }

    /** @return array<string, mixed> */
    private function analysis(int $questionId, string $reviewStatus, string $hashCharacter): array
    {
        return [
            'product_question_id' => $questionId,
            'primary_category' => 'product_details',
            'secondary_categories' => [],
            'customer_intent' => 'Ask whether the item has pockets.',
            'question_scope' => 'product_specific',
            'answerability' => 'direct',
            'risk_level' => 'low',
            'required_facts' => [],
            'missing_facts' => [],
            'response_moves' => ['direct_conclusion'],
            'reply_pattern' => 'direct_answer',
            'answer_assessment' => [],
            'automation_recommendation' => 'human_review',
            'confidence' => 0.9,
            'analysis_summary' => 'Test analysis.',
            'review_status' => $reviewStatus,
            'analyzer_version' => 'test',
            'input_hash' => str_repeat($hashCharacter, 64),
        ];
    }
}
