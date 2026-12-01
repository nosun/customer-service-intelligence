<?php

namespace Tests\Feature;

use App\Models\AiWorkflow;
use App\Models\CommerceProduct;
use App\Models\CommerceSite;
use App\Models\KnowledgeArticle;
use App\Models\ProductQuestion;
use App\Models\ProductQuestionDraft;
use App\Models\ProductQuestionDraftRequest;
use App\Services\Knowledge\KnowledgeResolver;
use App\Services\ProductQuestions\N8nProductQuestionDraftService;
use App\Services\ProductQuestions\ProductQuestionDraftInput;
use App\Services\ProductQuestions\ProductQuestionDraftPlanGuard;
use App\Services\ProductQuestions\ProductQuestionRequestAssessment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductQuestionRequestAssessmentTest extends TestCase
{
    use RefreshDatabase;

    private function requestRow(string $id = 'r1'): array
    {
        return ['id' => $id, 'source_quote' => 'line the bodice', 'intent' => 'request_other_customization', 'kind' => 'modification', 'operation' => 'add_coverage', 'part' => 'bodice', 'target' => 'cover tank top area', 'preserve' => ['sleeves unchanged'], 'stage' => 'before_production', 'material_requirement' => 'none', 'product_sn' => 'SN1'];
    }

    private function evaluate(array $requests, ?array $changes = null, ?string $site = 'dorriswedding'): array
    {
        $policy = KnowledgeArticle::where('key', 'qa_dorriswedding_routine_style_adjustments')->firstOrFail();
        $review = ['request_decomposition_complete' => true, 'request_assessments' => array_map(fn ($r) => ['request_id' => $r['id'], 'coverage_complete' => true, 'preserves_constraints' => true, 'verdict' => 'supported', 'material_and_stage_verified' => true, 'policy_evidence' => [['id' => $policy->id, 'version' => $policy->version]]], $requests)];
        $review = array_replace_recursive($review, $changes ?? []);
        $plan = ['answer_units' => array_map(fn ($r) => ['request_ids' => [$r['id']], 'covered_intents' => [$r['intent']], 'policy_ids' => [$policy->id], 'essential_unknowns' => []], $requests)];

        return app(ProductQuestionRequestAssessment::class)->assess($requests, ['request_other_customization'], ['product' => ['sn' => 'SN1']], $plan, $review, app(KnowledgeResolver::class)->available('product_question', $site), [$policy->id]);
    }

    public function test_supported_request_has_current_scoped_policy_evidence_before_removing_only_its_intent_block(): void
    {
        $result = $this->evaluate([$this->requestRow()]);
        $this->assertSame([], $result['reasons']);
        $this->assertSame(['request_other_customization'], $result['supported_intents']);
        $reasons = app(ProductQuestionDraftPlanGuard::class)->blockingReasons(['request_other_customization', 'ask_product_photos'], [], ['country_code_for_eta'], [], [], '', $result['supported_intents']);
        $this->assertNotContains('intent_requires_human_review:request_other_customization', $reasons);
        $this->assertContains('intent_requires_human_review:ask_product_photos', $reasons);
        $this->assertContains('missing_required_live_fact', $reasons);
    }

    public function test_material_order_identity_unknown_and_uncovered_structure_cannot_use_routine_policy(): void
    {
        foreach ([['material_requirement' => 'specified'], ['material_requirement' => 'unknown'], ['stage' => 'existing_order'], ['stage' => 'unknown'], ['operation' => 'remove_bra'], ['part' => 'bra'], ['product_sn' => 'OTHER'], ['target' => '']] as $change) {
            $result = $this->evaluate([array_replace($this->requestRow(), $change)]);
            $this->assertSame([], $result['supported_intents']);
            $this->assertContains('request_evidence_requires_review:request_other_customization', $result['reasons']);
        }
        $this->assertSame([], $this->evaluate([$this->requestRow()], site: 'unrelated-shop')['supported_intents']);
    }

    public function test_same_intent_requires_all_requests_supported_and_independently_reviewed(): void
    {
        $second = array_replace($this->requestRow('r2'), ['operation' => 'remove_bra']);
        $this->assertSame([], $this->evaluate([$this->requestRow(), $second])['supported_intents']);
        foreach ([['coverage_complete' => false], ['preserves_constraints' => false], ['material_and_stage_verified' => false], ['verdict' => 'needs_confirmation'], ['policy_evidence' => [['id' => 99999, 'version' => 2]]]] as $change) {
            $this->assertSame([], $this->evaluate([$this->requestRow()], ['request_assessments' => [$change]])['supported_intents']);
        }
        $this->assertContains('request_decomposition_unverified', $this->evaluate([$this->requestRow()], ['request_decomposition_complete' => false])['reasons']);
    }

    private function guidanceCase(): array
    {
        $request = array_replace($this->requestRow(), ['source_quote' => 'black with gold retained', 'intent' => 'request_custom_color', 'operation' => 'unknown', 'part' => 'unknown', 'target' => 'black dress', 'preserve' => ['gold retained'], 'material_requirement' => 'specified']);
        $guidance = ['text' => 'Confirmed: black with gold retained.', 'source' => 'admin_supplement', 'scope' => 'current_question_only', 'updated_by' => 1];
        $facts = ['product' => ['sn' => 'SN1', 'customizable' => 1], 'operator_guidance' => $guidance];
        $plan = ['answer_units' => [['request_ids' => ['r1'], 'covered_intents' => ['request_custom_color'], 'supported_answer_points' => ['Black with gold retained'], 'essential_unknowns' => [], 'guidance_evidence' => [['intent' => 'request_custom_color', 'quote' => $guidance['text']]]]]];
        $review = ['request_decomposition_complete' => true, 'guidance_conflicts' => [], 'guidance_supported_intents' => ['request_custom_color'], 'request_assessments' => [['request_id' => 'r1', 'coverage_complete' => true, 'preserves_constraints' => true, 'verdict' => 'supported', 'material_and_stage_verified' => true]]];

        return [$request, $facts, $plan, $review];
    }

    public function test_reviewed_current_question_admin_guidance_supports_only_its_covered_request(): void
    {
        [$request, $facts, $plan, $review] = $this->guidanceCase();
        $service = app(ProductQuestionRequestAssessment::class);
        $result = $service->assess([$request], ['request_custom_color'], $facts, $plan, $review, collect(), []);
        $this->assertSame([], $result['reasons']);
        $this->assertSame(['request_custom_color'], $result['supported_intents']);
        $this->assertSame('operator_guidance', $result['requests'][0]['evidence_source']);
        $second = array_replace($request, ['id' => 'r2', 'target' => 'another unconfirmed combination']);
        $result = $service->assess([$request, $second], ['request_custom_color'], $facts, $plan, $review, collect(), []);
        $this->assertSame([], $result['supported_intents']);
        $this->assertContains('request_not_independently_covered:r2', $result['reasons']);
        $plan['answer_units'][0]['request_ids'] = ['r1', 'r2'];
        $review['request_assessments'][] = [...$review['request_assessments'][0], 'request_id' => 'r2'];
        $result = $service->assess([$request, $second], ['request_custom_color'], $facts, $plan, $review, collect(), []);
        $this->assertSame([], $result['supported_intents']);
        $this->assertSame([false, false], array_column($result['requests'], 'supported'));
    }

    public function test_guidance_cannot_bypass_missing_conflicting_or_misattributed_request_evidence(): void
    {
        foreach (['missing', 'editorial', 'scope', 'source', 'quote', 'empty_quote', 'conflict', 'unreviewed', 'wrong_request', 'wrong_intent', 'unknown', 'uncovered', 'preserve', 'unsupported', 'stage', 'identity', 'target', 'material_unverified'] as $case) {
            [$request, $facts, $plan, $review] = $this->guidanceCase();
            switch ($case) {
                case 'missing': unset($facts['operator_guidance']);
                    break;
                case 'editorial': $facts['operator_guidance']['updated_by'] = null;
                    break;
                case 'scope': $facts['operator_guidance']['scope'] = 'global';
                    break;
                case 'source': $facts['operator_guidance']['source'] = 'customer';
                    break;
                case 'quote': $plan['answer_units'][0]['guidance_evidence'][0]['quote'] = 'invented approval';
                    break;
                case 'empty_quote': $plan['answer_units'][0]['guidance_evidence'][0]['quote'] = '';
                    break;
                case 'conflict': $review['guidance_conflicts'] = ['Current material conflict'];
                    break;
                case 'unreviewed': unset($review['guidance_supported_intents']);
                    break;
                case 'wrong_request': $plan['answer_units'][0]['request_ids'] = ['r2'];
                    break;
                case 'wrong_intent': $plan['answer_units'][0]['covered_intents'] = ['request_custom_length'];
                    break;
                case 'unknown': $plan['answer_units'][0]['essential_unknowns'] = ['gold material'];
                    break;
                case 'uncovered': $review['request_assessments'][0]['coverage_complete'] = false;
                    break;
                case 'preserve': $review['request_assessments'][0]['preserves_constraints'] = false;
                    break;
                case 'unsupported': $review['request_assessments'][0]['verdict'] = 'needs_confirmation';
                    break;
                case 'stage': $request['stage'] = 'existing_order';
                    break;
                case 'identity': $request['product_sn'] = 'OTHER';
                    break;
                case 'target': $request['target'] = '';
                    break;
                case 'material_unverified': $review['request_assessments'][0]['material_and_stage_verified'] = false;
                    break;
            }
            $result = app(ProductQuestionRequestAssessment::class)->assess([$request], ['request_custom_color'], $facts, $plan, $review, collect(), []);
            $this->assertSame([], $result['supported_intents'], $case);
            $this->assertContains('request_evidence_requires_review:request_custom_color', $result['reasons'], $case);
        }
    }

    public function test_candidate_retrieval_and_completion_use_the_leased_request_plan(): void
    {
        $site = CommerceSite::create(['site_key' => 'dorriswedding', 'name' => 'Test', 'admin_api_url' => 'https://example.test', 'api_token' => 'test']);
        $question = ProductQuestion::create(['commerce_site_id' => $site->id, 'external_id' => 100, 'sn' => 'SN1', 'question' => 'Please line the bodice', 'reply_status' => 'unanswered', 'remote_present' => true, 'raw_payload' => [], 'synced_at' => now()]);
        CommerceProduct::create(['commerce_site_id' => $site->id, 'sn' => 'SN1', 'product' => ['name' => 'Test dress', 'customizable' => 1], 'product_detail' => [], 'options' => [], 'images' => [], 'sync_status' => 'completed', 'payload_hash' => 'test', 'synced_at' => now()]);
        AiWorkflow::create(['workflow_key' => 'work/qa-draft-agent-v1', 'workflow_version' => '1.3.0', 'status' => 'evaluating', 'definition_checksum' => str_repeat('a', 64), 'prompt_version' => 'qa-requests-v1']);
        $request = ProductQuestionDraftRequest::create(['request_id' => 'request-evidence-test', 'product_question_id' => $question->id, 'workflow_key' => 'work/qa-draft-agent-v1', 'workflow_version' => '1.3.0', 'status' => 'running']);
        $service = app(N8nProductQuestionDraftService::class);
        $resolved = $service->resolveFacts($request, ['intents' => ['request_other_customization'], 'requests' => [$this->requestRow()]]);
        $policies = $service->policies($request->fresh(), ['request_other_customization'])['data'];
        $policy = KnowledgeArticle::where('key', 'qa_dorriswedding_routine_style_adjustments')->firstOrFail();
        $this->assertContains($policy->id, array_column($policies, 'id'));
        $this->assertSame($resolved['plan'], data_get($request->fresh()->input_snapshot, 'execution_plan'));
        $review = ['approved' => true, 'must_block' => false, 'covered_intents' => ['request_other_customization'], 'final_answer_en' => 'Yes, we can add bodice lining. Please record the coverage you want in Order Notes.', 'request_decomposition_complete' => true, 'request_assessments' => [['request_id' => 'r1', 'coverage_complete' => true, 'preserves_constraints' => true, 'verdict' => 'supported', 'material_and_stage_verified' => true, 'policy_evidence' => [['id' => $policy->id, 'version' => $policy->version]]]], 'quality_checks' => array_fill_keys(['factual_accuracy', 'relevance', 'actionable_guidance', 'natural_tone', 'decision_risks', 'intent_coverage', 'language_equivalence'], true), 'decision_plan' => ['version' => 'customer-decision-v1', 'customer_goal' => 'Add bodice lining', 'answer_units' => [['request_ids' => ['r1'], 'covered_intents' => ['request_other_customization'], 'policy_ids' => [$policy->id], 'essential_unknowns' => []]]]];
        $result = $service->complete($request->fresh(), ['plan' => $resolved['plan'], 'facts' => $resolved['facts'], 'fact_sources' => $resolved['sources'], 'missing_facts' => [], 'safety_flags' => [], 'policies' => $policies, 'review' => $review]);
        $this->assertSame('generated', $result['status']);
        $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
        $this->assertSame(['request_other_customization'], data_get($draft->usage, 'request_assessment.supported_intents'));
        $this->assertTrue($draft->requires_human_review);
        $tampered = ProductQuestionDraftRequest::create(['request_id' => 'request-tampered-test', 'product_question_id' => $question->id, 'workflow_key' => 'work/qa-draft-agent-v1', 'workflow_version' => '1.3.0', 'status' => 'running']);
        $resolved = $service->resolveFacts($tampered, ['intents' => ['request_other_customization'], 'requests' => [$this->requestRow()]]);
        $resolved['plan']['requests'][0]['target'] = 'A different request';
        try {
            $service->complete($tampered->fresh(), ['plan' => $resolved['plan']]);
            $this->fail('A completion cannot replace the leased request plan.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('differs from the leased plan', $exception->getMessage());
        }

    }

    public function test_completion_uses_stored_guidance_and_keeps_missing_conflicting_and_stale_guidance_blocked(): void
    {
        $site = CommerceSite::create(['site_key' => 'dressafford', 'name' => 'Test', 'admin_api_url' => 'https://example.test', 'api_token' => 'test']);
        CommerceProduct::create(['commerce_site_id' => $site->id, 'sn' => 'SN1', 'product' => ['name' => 'Test dress', 'type' => 'dress', 'customizable' => 1], 'product_detail' => [], 'options' => ['colors' => ['Black']], 'images' => [], 'sync_status' => 'completed', 'payload_hash' => 'test', 'synced_at' => now()]);
        AiWorkflow::create(['workflow_key' => 'work/qa-draft-agent-v1', 'workflow_version' => '1.3.1', 'status' => 'evaluating', 'definition_checksum' => str_repeat('a', 64), 'prompt_version' => 'qa-requests-v1']);
        $service = app(N8nProductQuestionDraftService::class);
        foreach (['confirmed', 'missing', 'conflict', 'stale'] as $index => $case) {
            [$row, $facts, $decision, $review] = $this->guidanceCase();
            $question = ProductQuestion::create(['commerce_site_id' => $site->id, 'external_id' => 200 + $index, 'sn' => 'SN1', 'question' => 'black with gold retained', 'reply_status' => 'unanswered', 'remote_present' => true, 'raw_payload' => [], 'synced_at' => now(), 'draft_guidance' => $case === 'missing' ? null : $facts['operator_guidance']['text'], 'draft_guidance_updated_by' => 1, 'draft_guidance_updated_at' => now()]);
            $input = app(ProductQuestionDraftInput::class)->capture($question, workflowVersion: '1.3.1');
            $request = ProductQuestionDraftRequest::create(['request_id' => 'guidance-'.$case, 'product_question_id' => $question->id, 'workflow_key' => 'work/qa-draft-agent-v1', 'workflow_version' => '1.3.1', 'input_hash' => $input['hash'], 'input_snapshot' => $input['snapshot'], 'status' => 'running']);
            $resolved = $service->resolveFacts($request, ['intents' => ['request_custom_color'], 'requests' => [$row]]);
            $policies = $service->policies($request->fresh(), ['request_custom_color'])['data'];
            $review = [...$review, 'approved' => true, 'must_block' => false, 'covered_intents' => ['request_custom_color'], 'final_answer_en' => 'Yes, the dress can be made in black with the gold embellishments unchanged. Select Black and record the requirement in Order Notes.', 'quality_checks' => array_fill_keys(['factual_accuracy', 'relevance', 'actionable_guidance', 'natural_tone', 'decision_risks', 'intent_coverage', 'language_equivalence'], true), 'decision_plan' => [...$decision, 'version' => 'customer-decision-v1', 'customer_goal' => 'Black with gold retained']];
            if ($case === 'conflict') {
                $review['guidance_conflicts'] = ['Current material evidence conflicts'];
            }
            if ($case === 'stale') {
                $question->update(['draft_guidance' => 'A different confirmation']);
            }
            // A completion payload cannot invent or replace the stored operator guidance.
            $payloadFacts = [...$resolved['facts'], 'operator_guidance' => $facts['operator_guidance']];
            try {
                $result = $service->complete($request->fresh(), ['plan' => $resolved['plan'], 'facts' => $payloadFacts, 'fact_sources' => $resolved['sources'], 'missing_facts' => [], 'safety_flags' => [], 'policies' => $policies, 'review' => $review]);
                $this->assertNotSame('stale', $case);
                $this->assertSame($case === 'confirmed' ? 'generated' : 'blocked', $result['status'], $case);
                $draft = ProductQuestionDraft::findOrFail($result['draft_id']);
                $this->assertTrue($draft->requires_human_review);
                if ($case === 'confirmed') {
                    $this->assertSame('operator_guidance', data_get($draft->usage, 'request_assessment.requests.0.evidence_source'));
                } elseif ($case === 'missing') {
                    $this->assertArrayNotHasKey('operator_guidance', $draft->facts);
                }
            } catch (\RuntimeException $exception) {
                $this->assertSame('stale', $case, $exception->getMessage());
                $this->assertSame('stale', $request->fresh()->status);
                $this->assertNull($request->fresh()->product_question_draft_id);
            }
        }
    }

    public function test_scheduler_does_not_retry_or_expire_hidden_research_replays(): void
    {
        $site = CommerceSite::create(['site_key' => 'dorriswedding', 'name' => 'Test', 'admin_api_url' => 'https://example.test', 'api_token' => 'test']);
        $question = ProductQuestion::create(['commerce_site_id' => $site->id, 'external_id' => 123, 'name' => '__CSI_N8N_REPLAY__', 'sn' => 'SN1', 'question' => 'Test', 'reply_status' => 'unanswered', 'raw_payload' => [], 'synced_at' => now()]);
        foreach (['queued', 'running'] as $status) {
            $request = ProductQuestionDraftRequest::create(['request_id' => 'isolated-'.$status, 'product_question_id' => $question->id, 'workflow_key' => 'work/qa-draft-agent-v1', 'workflow_version' => '1.3.1', 'status' => $status]);
            ProductQuestionDraftRequest::whereKey($request->id)->update(['updated_at' => now()->subHour()]);
        }
        $real = ProductQuestion::create(['commerce_site_id' => $site->id, 'external_id' => 124, 'name' => 'Customer', 'sn' => 'SN1', 'question' => 'Real question', 'reply_status' => 'unanswered', 'raw_payload' => [], 'synced_at' => now()]);
        $expired = ProductQuestionDraftRequest::create(['request_id' => 'real-running', 'product_question_id' => $real->id, 'workflow_key' => 'work/qa-draft-agent-v1', 'workflow_version' => '1.1.0', 'status' => 'running']);
        ProductQuestionDraftRequest::whereKey($expired->id)->update(['updated_at' => now()->subHour()]);
        Http::preventStrayRequests();
        $this->artisan('product-questions:reap-draft-requests')->expectsOutput('retried=0 failed=1')->assertSuccessful();
        $this->assertSame('failed', $expired->fresh()->status);
        $this->assertSame(['queued', 'running'], ProductQuestionDraftRequest::where('product_question_id', $question->id)->orderBy('id')->pluck('status')->all());
        Http::assertNothingSent();
    }

    public function test_decomposition_keeps_same_intent_requests_and_rejects_unanchored_quotes(): void
    {
        $service = app(ProductQuestionRequestAssessment::class);
        $first = $this->requestRow();
        $second = array_replace($this->requestRow('r2'), ['source_quote' => 'keep sleeves']);
        $requests = $service->normalize('Please line the bodice, keep sleeves', [$first, $second, array_replace($first, ['id' => 'r3', 'source_quote' => 'invented request'])], ['request_other_customization']);
        $this->assertCount(2, $requests);
        $this->assertSame(['r1', 'r2'], array_column($requests, 'id'));
        $this->assertContains('qa_dorriswedding_routine_style_adjustments', $service->relatedKeys($requests));
        $this->assertSame([], $service->normalize('question', 'invalid', []));
    }
}
