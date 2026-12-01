<?php

namespace Tests\Feature;

use App\Models\KnowledgeArticle;
use App\Services\Knowledge\KnowledgeResolver;
use App\Services\ProductQuestions\ProductQuestionRequestAssessment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShoulderPolicyRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_shoulder_neckline_change_keeps_all_existing_evidence_guards(): void
    {
        $policy = KnowledgeArticle::where('key', 'qa_dorriswedding_routine_style_adjustments')->firstOrFail();
        $row = ['id' => 'r1', 'source_quote' => 'on the shoulder not hanging off', 'intent' => 'request_change_neckline', 'kind' => 'modification', 'operation' => 'change_neckline', 'part' => 'shoulder', 'target' => 'on-shoulder instead of off-shoulder', 'preserve' => [], 'stage' => 'before_production', 'material_requirement' => 'none', 'product_sn' => 'SN1'];
        $plan = ['answer_units' => [['request_ids' => ['r1'], 'covered_intents' => ['request_change_neckline'], 'policy_ids' => [$policy->id], 'essential_unknowns' => []]]];
        $review = ['request_decomposition_complete' => true, 'request_assessments' => [['request_id' => 'r1', 'coverage_complete' => true, 'preserves_constraints' => true, 'verdict' => 'supported', 'material_and_stage_verified' => true, 'policy_evidence' => [['id' => $policy->id, 'version' => $policy->version]]]]];
        $facts = ['product' => ['sn' => 'SN1', 'customizable' => 1]];
        $articles = app(KnowledgeResolver::class)->available('product_question', 'dressafford');
        $service = app(ProductQuestionRequestAssessment::class);
        $evaluate = fn ($r, $f, $p, $v, $a, $ids) => $service->assess([$r], ['request_change_neckline'], $f, $p, $v, $a, $ids);
        $supported = $evaluate($row, $facts, $plan, $review, $articles, [$policy->id]);
        $this->assertSame(['request_change_neckline'], $supported['supported_intents']);
        $this->assertSame('verified_policy', $supported['requests'][0]['evidence_source']);
        foreach ([['part' => 'bra'], ['part' => 'back'], ['operation' => 'remove_bra'], ['stage' => 'existing_order'], ['stage' => 'unknown'], ['material_requirement' => 'specified'], ['material_requirement' => 'unknown'], ['product_sn' => 'OTHER'], ['target' => '']] as $change) {
            $this->assertSame([], $evaluate(array_replace($row, $change), $facts, $plan, $review, $articles, [$policy->id])['supported_intents']);
        }
        $this->assertSame([], $evaluate($row, ['product' => ['sn' => 'SN1', 'customizable' => 0]], $plan, $review, $articles, [$policy->id])['supported_intents']);
        $this->assertSame([], $evaluate($row, $facts, $plan, $review, $articles, [])['supported_intents']);
        $this->assertSame([], $evaluate($row, $facts, $plan, $review, collect(), [$policy->id])['supported_intents']);
        foreach ([['material_and_stage_verified' => false], ['coverage_complete' => false], ['preserves_constraints' => false], ['policy_evidence' => [['id' => $policy->id, 'version' => 999]]]] as $change) {
            $invalid = $review;
            $invalid['request_assessments'][0] = array_replace($invalid['request_assessments'][0], $change);
            $this->assertSame([], $evaluate($row, $facts, $plan, $invalid, $articles, [$policy->id])['supported_intents']);
        }
        $unknown = $plan;
        $unknown['answer_units'][0]['essential_unknowns'] = ['material confirmation'];
        $this->assertSame([], $evaluate($row, $facts, $unknown, $review, $articles, [$policy->id])['supported_intents']);
    }
}
