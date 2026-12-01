<?php

namespace Tests\Feature;

use App\Models\CommerceSite;
use App\Models\KnowledgeArticle;
use App\Models\ProductQuestion;
use App\Services\Knowledge\KnowledgeResolver;
use App\Services\ProductQuestions\KnowledgeArticleVersionPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DorrisWeddingCustomizationKnowledgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_confirmed_rules_are_retrievable_without_publishing_historical_observations(): void
    {
        $resolver = app(KnowledgeResolver::class);
        $pack = json_decode(file_get_contents(resource_path('data/dorriswedding-customization-knowledge-v1.json')), true, 512, JSON_THROW_ON_ERROR);

        foreach ($pack['articles'] as $entry) {
            $article = KnowledgeArticle::where('key', $entry['key'])->firstOrFail();
            $this->assertSame($entry['status'], $article->status);
            $this->assertSame(app(KnowledgeArticleVersionPublisher::class)->snapshot($article), $article->versions()->where('version', $article->version)->firstOrFail()->snapshot);
            if ($entry['status'] === 'observed') {
                $this->assertSame(0, $article->bindings()->count());
                $this->assertSame('draft', $article->versions()->firstOrFail()->status);
                $this->assertNotContains($article->id, $resolver->available('product_question', 'dorriswedding')->pluck('id'));

                continue;
            }
            foreach ($entry['intents'] as $intent) {
                $this->assertContains($article->id, $resolver->forIntents('product_question', 'dorriswedding.com', [$intent])->pluck('id'));
                foreach (['dressafford', 'ellenbridals'] as $site) {
                    $this->assertContains($article->id, $resolver->forIntents('product_question', $site, [$intent])->pluck('id'));
                }
                $this->assertNotContains($article->id, $resolver->forIntents('product_question', 'unrelated-shop', [$intent])->pluck('id'));
            }
        }

        // Site rules must not shadow independent Custom Size, return, or order-note policies.
        foreach (['request_custom_size', 'ask_return_policy'] as $intent) {
            // Some legacy policy migrations require reviewed production evidence.
            $baseline = KnowledgeArticle::firstOrCreate(['key' => 'qa_global_'.$intent], [
                'title' => 'Independent policy fixture', 'knowledge_type' => 'policy',
                'status' => 'verified', 'site_key' => null, 'version' => 1,
                'automation_tier' => 'draft_sensitive',
            ]);
            $resolver->bind($baseline, 'product_question', $intent);
            $this->assertContains('qa_global_'.$intent, $resolver->forIntents('product_question', 'dorriswedding', [$intent])->pluck('key'));
        }
        $this->assertContains('qa_process_confirmed_order_requirements', $resolver->forIntents('product_question', 'dorriswedding', ['request_mix_designs'])->pluck('key'));

        $migration = require database_path('migrations/2026_10_30_000067_publish_dorriswedding_customization_knowledge.php');
        $migration->up();
        foreach ($pack['articles'] as $entry) {
            $article = KnowledgeArticle::where('key', $entry['key'])->firstOrFail();
            $this->assertSame($entry['status'] === 'verified' ? 2 : 1, $article->versions()->count());
            $this->assertSame(count($entry['intents']), $article->bindings()->count());
        }
    }

    public function test_research_has_48_distinct_sources_with_verbatim_answer_evidence(): void
    {
        $corpus = json_decode(file_get_contents(resource_path('data/dorriswedding-customization-research-20261030.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(48, $corpus['records']);
        $this->assertCount(48, array_unique(array_column($corpus['records'], 'external_id')));
        $this->assertSame(48, array_sum($corpus['category_counts']));
        foreach ($corpus['records'] as $record) {
            $this->assertSame(hash('sha256', $record['question']."\n".$record['answer']), $record['source_hash']);
            foreach ($record['evidence_quotes'] as $quote) {
                $this->assertStringContainsString($quote, $record['answer'], 'Evidence must be verbatim for local source '.$record['id']);
            }
            $this->assertNotEmpty($record['reviewed_current_handling']);
        }
        $pack = json_decode(file_get_contents(resource_path('data/dorriswedding-customization-knowledge-v1.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($pack['articles'] as $entry) {
            $this->assertSame([], array_diff($entry['evidence_question_ids'], array_column($corpus['records'], 'id')));
        }
    }

    public function test_history_links_resolve_remote_identity_instead_of_snapshot_local_ids(): void
    {
        $site = CommerceSite::firstOrCreate(['site_key' => 'dorriswedding'], [
            'name' => 'DorrisWedding', 'admin_api_url' => 'https://www.dorriswedding.test',
            'api_token' => 'test-only',
        ]);
        $corpus = json_decode(file_get_contents(resource_path('data/dorriswedding-customization-research-20261030.json')), true, 512, JSON_THROW_ON_ERROR);
        $source = $corpus['records'][0];
        $question = ProductQuestion::create([
            'commerce_site_id' => $site->id, 'external_id' => $source['external_id'],
            'sn' => $source['sn'], 'question' => $source['question'],
            'answer' => $source['answer'], 'reply_status' => 'answered',
            'raw_payload' => [], 'synced_at' => now(),
        ]);
        $this->assertNotEquals($source['id'], $question->id);
        $migration = require database_path('migrations/2026_10_30_000067_publish_dorriswedding_customization_knowledge.php');
        $migration->up();
        $article = KnowledgeArticle::where('key', 'qa_dorriswedding_routine_length_adjustments')->firstOrFail();
        $evidence = DB::table('product_question_strategy_evidence')->where('knowledge_article_id', $article->id)->get();
        $this->assertSame([$question->id], $evidence->pluck('product_question_id')->all());
        $this->assertSame('historical_example', $evidence->first()->evidence_role);
        $migration->up();
        $this->assertSame(1, DB::table('product_question_strategy_evidence')->where('knowledge_article_id', $article->id)->count());
    }
}
