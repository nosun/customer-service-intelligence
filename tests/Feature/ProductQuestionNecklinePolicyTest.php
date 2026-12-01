<?php

namespace Tests\Feature;

use App\Models\KnowledgeArticle;
use App\Services\Knowledge\KnowledgeResolver;
use App\Services\ProductQuestions\KnowledgeArticleVersionPublisher;
use App\Services\ProductQuestions\ProductQuestionDraftPlanGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductQuestionNecklinePolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_raised_neckline_policy_is_published_scoped_and_idempotent(): void
    {
        $article = KnowledgeArticle::where('key', 'qa_dressafford_raise_neckline')->firstOrFail();
        $resolver = app(KnowledgeResolver::class);
        $this->assertSame('verified', $article->status);
        $this->assertContains($article->id, $resolver->forIntents('product_question', 'dressafford.com', ['request_change_neckline'])->pluck('id'));
        $this->assertNotContains($article->id, $resolver->forIntents('product_question', 'dorrisbridal', ['request_change_neckline'])->pluck('id'));
        $this->assertNotContains($article->id, $resolver->forIntents('product_question', 'dressafford', ['request_change_back'])->pluck('id'));
        $this->assertSame(app(KnowledgeArticleVersionPublisher::class)->snapshot($article), $article->versions()->firstOrFail()->snapshot);
        $this->assertStringContainsString('Order Notes', implode(' ', $article->policy_rules));

        $migration = require database_path('migrations/2026_10_27_000065_verify_dressafford_raise_neckline.php');
        $migration->up();
        $this->assertSame(1, $article->versions()->count());
        $this->assertSame(1, $article->bindings()->count());
    }

    public function test_only_raising_neckline_with_verified_policy_can_pass_without_case_guidance(): void
    {
        $guard = app(ProductQuestionDraftPlanGuard::class);
        $reason = 'intent_requires_human_review:request_change_neckline';
        $policyIntents = app(KnowledgeResolver::class)->forIntents('product_question', 'dressafford', ['request_change_neckline'])
            ->flatMap(fn ($article) => app(KnowledgeResolver::class)->intentKeys($article))->unique()->all();
        foreach (['Can you make the neckline higher?', 'Could you raise the neckline?', '领口可以改高吗？'] as $question) {
            if (str_contains($question, 'neckline')) {
                $this->assertContains('request_change_neckline', $guard->normalizeIntents($question, []));
            }
            $this->assertNotContains($reason, $guard->blockingReasons(['request_change_neckline'], [], [], $policyIntents, [], $question));
            $this->assertContains($reason, $guard->blockingReasons(['request_change_neckline'], [], [], [], [], $question));
        }
        foreach (['Can you lower the neckline?', 'Can you change the neckline to a V-neck?', 'Can you make the neckline higher or lower?', 'Can you make this strapless with a higher neckline?'] as $question) {
            $this->assertContains($reason, $guard->blockingReasons(['request_change_neckline'], [], [], $policyIntents, [], $question));
        }
        $this->assertContains('intent_requires_human_review:request_change_back', $guard->blockingReasons(
            ['request_change_neckline', 'request_change_back'], [], [], $policyIntents, [],
            'Can you make the neckline higher and change the back?',
        ));
    }
}
