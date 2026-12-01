<?php

namespace Tests\Feature;

use App\Models\KnowledgeArticle;
use App\Services\Knowledge\KnowledgeResolver;
use App\Services\Knowledge\WeKnoraPublisher;
use App\Services\ProductQuestions\KnowledgeArticleVersionPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class SharedProductionKnowledgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_scope_is_explicit_and_preserved_by_versioned_edits(): void
    {
        $article = KnowledgeArticle::where('key', 'qa_dorriswedding_routine_length_adjustments')->firstOrFail();
        $resolver = app(KnowledgeResolver::class);
        foreach (['dorriswedding', 'dressafford.com', 'ellenbridals.com'] as $site) {
            $this->assertContains($article->id, $resolver->available('product_question', $site)->pluck('id'));
        }
        foreach ([null, '', 'other-shop', 'other-shop.com'] as $site) {
            $this->assertNotContains($article->id, $resolver->available('product_question', $site)->pluck('id'));
        }
        $publisher = app(KnowledgeArticleVersionPublisher::class);
        $draft = $publisher->createDraft($article, ['title' => 'Updated title'], 'Scope preserved', 1);
        $this->assertSame($article->site_keys, $draft->snapshot['site_keys']);
        $this->assertSame($article->site_keys, $publisher->publish($draft, 1)->site_keys);
        $this->assertNull($article->fresh()->site_key);
    }

    public function test_shared_scope_rejects_ambiguous_or_invalid_lists(): void
    {
        $article = KnowledgeArticle::where('key', 'qa_dorriswedding_routine_length_adjustments')->firstOrFail();
        $publisher = app(KnowledgeArticleVersionPublisher::class);
        foreach ([[], 'dressafford', ['dressafford', 'dressafford'], ['Bad.Site'], [null], ['site' => 'dressafford']] as $scope) {
            try {
                $publisher->createDraft($article, ['site_keys' => $scope], 'Invalid', 1);
                $this->fail('Invalid shared scope was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Shared site scope', $exception->getMessage());
            }
        }
        $this->expectException(RuntimeException::class);
        $publisher->createDraft($article, ['site_key' => 'dressafford'], 'Ambiguous scope', 1);
    }

    public function test_specific_site_overrides_shared_and_shared_overrides_global(): void
    {
        $resolver = app(KnowledgeResolver::class);
        $shared = KnowledgeArticle::where('key', 'qa_dorriswedding_routine_length_adjustments')->firstOrFail();
        $shared = $shared->replicate();
        $shared->key = 'scope_test_shared';
        $shared->save();
        $global = $shared->replicate();
        $global->key = 'scope_test_global';
        $global->site_keys = null;
        $global->save();
        $resolver->bind($global, 'product_question', 'scope_test', priority: 999);
        $resolver->bind($shared, 'product_question', 'scope_test', priority: 1);
        $this->assertSame([$shared->id], $resolver->forIntents('product_question', 'dressafford', ['scope_test'])->whereIn('key', ['scope_test_global', 'scope_test_single', $shared->key])->pluck('id')->all());
        $single = $global->replicate();
        $single->key = 'scope_test_single';
        $single->site_key = 'dressafford';
        $single->save();
        $resolver->bind($single, 'product_question', 'scope_test', priority: 1);
        $this->assertSame([$single->id], $resolver->forIntents('product_question', 'dressafford', ['scope_test'])->whereIn('key', ['scope_test_global', 'scope_test_single', $shared->key])->pluck('id')->all());
        $this->assertSame([$global->id], $resolver->forIntents('product_question', null, ['scope_test'])->whereIn('key', ['scope_test_global', 'scope_test_single', $shared->key])->pluck('id')->all());
    }

    public function test_shared_scope_cannot_be_exported_as_global_knowledge(): void
    {
        $article = KnowledgeArticle::where('key', 'qa_dorriswedding_routine_length_adjustments')->firstOrFail();
        $publisher = app(KnowledgeArticleVersionPublisher::class);
        $article = $publisher->publish($publisher->createDraft($article, [], 'Reviewed', 1), 2);
        config(['weknora.publish_enabled' => true]);
        Http::preventStrayRequests();
        try {
            app(WeKnoraPublisher::class)->sync($article);
            $this->fail('Shared scope must never fall back to a global export.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Shared-site knowledge', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_boundary_research_keeps_holdout_out_of_published_evidence(): void
    {
        $corpus = json_decode(file_get_contents(resource_path('data/shared-production-customization-research-20261030-b2.json')), true, 512, JSON_THROW_ON_ERROR);
        $prior = json_decode(file_get_contents(resource_path('data/dorriswedding-customization-research-20261030.json')), true, 512, JSON_THROW_ON_ERROR);
        $records = collect($corpus['records']);
        $this->assertCount(30, $records);
        $this->assertCount(30, $records->pluck('id')->unique());
        $this->assertSame([], array_values(array_intersect($records->pluck('id')->all(), array_column($prior['records'], 'id'))));
        $this->assertCount(20, $records->where('split', 'exploration'));
        $this->assertCount(10, $records->where('split', 'holdout'));
        foreach ($records as $record) {
            $this->assertSame(hash('sha256', $record['question']."\n".$record['answer']), $record['source_hash']);
            if ($record['split'] === 'holdout') {
                $this->assertNotEmpty($record['frozen_expectations']);
                $this->assertArrayNotHasKey('review', $record);
            } else {
                foreach ($record['review']['exact_quotes'] as $quote) {
                    $this->assertStringContainsString($quote, $record['answer']);
                }
            }
        }
        $pack = json_decode(file_get_contents(resource_path('data/shared-production-customization-knowledge-v2.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($pack['articles'] as $entry) {
            $this->assertSame([], array_values(array_diff($entry['additional_evidence_question_ids'], $records->where('split', 'exploration')->pluck('id')->all())));
            $article = KnowledgeArticle::where('key', $entry['key'])->firstOrFail();
            if ($entry['status'] === 'observed') {
                $this->assertSame(0, $article->bindings()->count());
            } else {
                $this->assertEquals($entry['content'], app(KnowledgeArticleVersionPublisher::class)->snapshot($article));
                $this->assertCount(2, $article->versions);
            }
        }
        $migration = require database_path('migrations/2026_10_30_000069_share_production_customization_knowledge.php');
        $migration->up();
        foreach ($pack['articles'] as $entry) {
            $article = KnowledgeArticle::where('key', $entry['key'])->firstOrFail();
            $this->assertSame($entry['status'] === 'verified' ? 2 : 1, $article->versions()->count());
        }
    }
}
