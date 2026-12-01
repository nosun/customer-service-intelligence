<?php

namespace Tests\Feature;

use App\Models\CommerceSite;
use App\Models\KnowledgeArticle;
use App\Models\ProductQuestion;
use App\Models\ProductQuestionDraftRequest;
use App\Services\Knowledge\KnowledgeResolver;
use App\Services\ProductQuestions\KnowledgeArticleVersionPublisher;
use App\Services\ProductQuestions\N8nProductQuestionDraftService;
use App\Services\ProductQuestions\ProductQuestionDraftPlanGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductQuestionRequestPrinciplesTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_process_reaches_misclassified_questions_without_shadowing_capability_policies(): void
    {
        $resolver = app(KnowledgeResolver::class);
        $process = KnowledgeArticle::where('key', 'qa_shared_request_interpretation_principles')->firstOrFail();
        foreach (['dorriswedding', 'dressafford.com', 'ellenbridals'] as $site) {
            foreach (['request_other_customization', 'ask_lining', 'request_change_neckline'] as $intent) {
                $articles = $resolver->forIntents('product_question', $site, [$intent]);
                $this->assertContains($process->id, $articles->pluck('id'));
                $this->assertGreaterThan(1, $articles->count());
            }
        }
        foreach ([null, 'other-shop'] as $site) {
            $this->assertNotContains($process->id, $resolver->available('product_question', $site)->pluck('id'));
        }
        $this->assertNotContains($process->id, $resolver->available('ticket', 'dorriswedding')->pluck('id'));
        $site = CommerceSite::create(['site_key' => 'dorriswedding', 'name' => 'DorrisWedding', 'admin_api_url' => 'https://example.test', 'api_token' => 'test']);
        $question = ProductQuestion::create(['commerce_site_id' => $site->id, 'external_id' => 90001, 'sn' => 'test', 'question' => 'Could the lining cover a tank top area?', 'reply_status' => 'unanswered', 'raw_payload' => [], 'synced_at' => now()]);
        $request = ProductQuestionDraftRequest::create(['request_id' => 'principles-test', 'product_question_id' => $question->id, 'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY, 'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION, 'input_hash' => 'test', 'status' => 'queued']);
        $policies = app(N8nProductQuestionDraftService::class)->policies($request, ['request_other_customization'])['data'];
        $this->assertSame($process->policy_rules, collect($policies)->firstWhere('id', $process->id)['policy_rules']);
        // Interpretation knowledge cannot turn off the independent alteration gate.
        $this->assertContains('intent_requires_human_review:request_custom_length', app(ProductQuestionDraftPlanGuard::class)->blockingReasons(['request_custom_length'], [], [], ['*']));
    }

    public function test_sources_are_distinct_verbatim_and_holdout_is_excluded_from_knowledge(): void
    {
        $corpus = json_decode(file_get_contents(resource_path('data/dorriswedding-request-principles-research-20261030-b3.json')), true, 512, JSON_THROW_ON_ERROR);
        $records = collect($corpus['records']);
        $this->assertCount(24, $records);
        $this->assertCount(24, $records->pluck('id')->unique());
        $this->assertCount(18, $records->where('split', 'exploration'));
        $this->assertCount(6, $records->where('split', 'holdout'));
        foreach (['dorriswedding-customization-research-20261030.json', 'shared-production-customization-research-20261030-b2.json'] as $file) {
            $prior = json_decode(file_get_contents(resource_path('data/'.$file)), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame([], $records->pluck('id')->intersect(array_column($prior['records'], 'id'))->values()->all());
        }
        foreach ($records as $record) {
            $this->assertSame(hash('sha256', $record['question']."\n".$record['answer']), $record['source_hash']);
            if ($record['split'] === 'holdout') {
                $this->assertArrayNotHasKey('review', $record);
                $this->assertNotEmpty($record['frozen_expectations']);
            } else {
                foreach ($record['review']['exact_quotes'] as $quote) {
                    $this->assertStringContainsString($quote, $record['answer']);
                }
            }
        }
        $pack = json_decode(file_get_contents(resource_path('data/shared-request-interpretation-knowledge-v1.json')), true, 512, JSON_THROW_ON_ERROR);
        $entry = $pack['articles'][0];
        $this->assertEqualsCanonicalizing($records->where('split', 'exploration')->pluck('id')->all(), $entry['evidence_question_ids']);
        $article = KnowledgeArticle::where('key', $entry['key'])->firstOrFail();
        $this->assertEquals($entry['content'], app(KnowledgeArticleVersionPublisher::class)->snapshot($article));
        $migration = require database_path('migrations/2026_10_30_000070_publish_shared_request_interpretation_principles.php');
        $migration->up();
        $this->assertSame(1, $article->versions()->count());
        $this->assertSame(1, $article->bindings()->count());
    }
}
