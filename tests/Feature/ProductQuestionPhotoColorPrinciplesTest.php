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

class ProductQuestionPhotoColorPrinciplesTest extends TestCase
{
    use RefreshDatabase;

    public function test_process_is_available_on_three_sites_without_shadowing_specific_policies(): void
    {
        $resolver = app(KnowledgeResolver::class);
        $process = KnowledgeArticle::where('key', 'qa_shared_photo_color_fabric_principles')->firstOrFail();
        // Commercial policies are imported separately from migrations in production.
        foreach (['ask_swatch', 'request_custom_color'] as $intent) {
            $specific = KnowledgeArticle::firstOrCreate(['key' => 'qa_global_'.$intent], [
                'title' => $intent, 'status' => 'verified', 'knowledge_type' => 'policy',
                'version' => 1, 'automation_tier' => 'draft_sensitive',
            ]);
            $resolver->bind($specific, 'product_question', $intent);
        }
        foreach (['dorriswedding', 'dressafford.com', 'ellenbridals'] as $site) {
            foreach (['ask_color_photos', 'ask_fabric', 'unclear_or_multi_intent'] as $intent) {
                $this->assertContains($process->id, $resolver->forIntents('product_question', $site, [$intent])->pluck('id'));
            }
            $process->bindings()->update(['enabled' => false]);
            $baseline = $resolver->forIntents('product_question', $site, ['ask_swatch', 'request_custom_color'])->pluck('key')->all();
            $process->bindings()->update(['enabled' => true]);
            $keys = $resolver->forIntents('product_question', $site, ['ask_swatch', 'request_custom_color'])->pluck('key');
            $this->assertContains('qa_global_ask_swatch', $keys);
            $this->assertContains($process->key, $keys);
            $this->assertEqualsCanonicalizing([...$baseline, $process->key], $keys->all());
        }
        foreach ([null, 'unrelated-shop'] as $site) {
            $this->assertNotContains($process->id, $resolver->available('product_question', $site)->pluck('id'));
        }
        $this->assertNotContains($process->id, $resolver->available('ticket', 'dorriswedding')->pluck('id'));

        $site = CommerceSite::create(['site_key' => 'dorriswedding', 'name' => 'DorrisWedding', 'admin_api_url' => 'https://example.test', 'api_token' => 'test']);
        $question = ProductQuestion::create(['commerce_site_id' => $site->id, 'external_id' => 99071, 'sn' => 'test', 'question' => 'Can I see the back in Blue?', 'reply_status' => 'unanswered', 'raw_payload' => [], 'synced_at' => now()]);
        $request = ProductQuestionDraftRequest::create(['request_id' => 'photo-process-test', 'product_question_id' => $question->id, 'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY, 'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION, 'input_hash' => 'test', 'status' => 'queued']);
        $policies = collect(app(N8nProductQuestionDraftService::class)->policies($request, ['ask_color_photos'])['data']);
        $this->assertSame($process->policy_rules, $policies->firstWhere('id', $process->id)['policy_rules']);
        // Process knowledge does not supply missing capabilities to the backend gate.
        $this->assertContains('intent_requires_human_review:request_custom_color', app(ProductQuestionDraftPlanGuard::class)->blockingReasons(['request_custom_color'], [], [], ['*']));
    }

    public function test_reviewed_sources_are_new_and_migration_preserves_later_edits(): void
    {
        $corpus = json_decode(file_get_contents(resource_path('data/dorriswedding-photo-color-fabric-research-20261030-b2.json')), true, 512, JSON_THROW_ON_ERROR);
        $prior = json_decode(file_get_contents(resource_path('data/dorriswedding-photo-color-fabric-research-20261030.json')), true, 512, JSON_THROW_ON_ERROR);
        $records = collect($corpus['records']);
        $this->assertCount(30, $records);
        $this->assertCount(30, $records->pluck('id')->unique());
        $this->assertSame([], $records->pluck('id')->intersect(array_column($prior['records'], 'id'))->values()->all());
        foreach ($records as $record) {
            $this->assertSame(hash('sha256', $record['question']."\n".$record['answer']), $record['source_hash']);
            $this->assertSame('synced_raw_payload.answer', $record['source']);
            foreach ($record['review']['exact_quotes'] as $quote) {
                $this->assertNotEmpty($quote);
                $this->assertStringContainsString($quote, $record['answer']);
            }
        }
        $pack = json_decode(file_get_contents(resource_path('data/shared-photo-color-fabric-principles-v1.json')), true, 512, JSON_THROW_ON_ERROR);
        $entry = $pack['articles'][0];
        $this->assertEqualsCanonicalizing($records->pluck('id')->all(), $entry['evidence_question_ids']);
        $article = KnowledgeArticle::where('key', $entry['key'])->firstOrFail();
        $publisher = app(KnowledgeArticleVersionPublisher::class);
        $this->assertEquals($entry['content'], $publisher->snapshot($article));

        $article = $publisher->publish($publisher->createDraft($article, ['title' => 'Reviewed later title'], 'Later revision', 1), 1);
        $article->bindings()->update(['enabled' => false]);
        $migration = require database_path('migrations/2026_10_30_000071_publish_photo_color_fabric_principles.php');
        $migration->up();
        $this->assertSame('Reviewed later title', $article->fresh()->title);
        $this->assertSame(2, $article->versions()->count());
        $this->assertSame(1, $article->bindings()->count());
        $this->assertFalse($article->bindings()->first()->enabled);
    }
}
