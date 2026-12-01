<?php

use App\Models\CommerceSite;
use App\Models\KnowledgeArticle;
use App\Models\ProductQuestion;
use App\Services\Knowledge\KnowledgeResolver;
use App\Services\ProductQuestions\KnowledgeArticleVersionPublisher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $pack = json_decode(file_get_contents(resource_path('data/shared-request-interpretation-knowledge-v1.json')), true, 512, JSON_THROW_ON_ERROR);
        $corpus = json_decode(file_get_contents(resource_path('data/dorriswedding-request-principles-research-20261030-b3.json')), true, 512, JSON_THROW_ON_ERROR);
        $records = array_column($corpus['records'], null, 'id');
        DB::transaction(function () use ($pack, $records): void {
            $site = CommerceSite::where('site_key', 'dorriswedding')->first();
            foreach ($pack['articles'] as $entry) {
                $article = KnowledgeArticle::firstOrCreate(['key' => $entry['key']], [
                    ...$entry['content'], 'status' => $entry['status'], 'version' => 1, 'reviewed_at' => now(),
                ]);
                // Re-running must not overwrite later reviewed edits or rejected scope changes.
                if ($article->wasRecentlyCreated) {
                    $article->versions()->create([
                        'version' => 1, 'status' => 'published',
                        'snapshot' => app(KnowledgeArticleVersionPublisher::class)->snapshot($article),
                        'change_summary' => '将负责人已确认范围与历史问答反例整理为解释原则；不新增历史推断的通用能力。',
                        'reviewed_at' => now(), 'published_at' => now(),
                    ]);
                    foreach ($entry['intents'] as $intent) {
                        app(KnowledgeResolver::class)->bind($article, 'product_question', $intent, priority: 100);
                    }
                }
                foreach ($entry['evidence_question_ids'] as $id) {
                    $record = $records[$id] ?? null;
                    if ($record === null || $record['split'] !== 'exploration') {
                        throw new RuntimeException('Only reviewed exploration records may support knowledge.');
                    }
                    if ($site === null) {
                        continue;
                    }
                    $question = ProductQuestion::where('commerce_site_id', $site->id)
                        ->where('external_id', $record['external_id'])->where('sn', $record['sn'])->first();
                    if ($question === null) {
                        continue;
                    }
                    DB::table('product_question_strategy_evidence')->updateOrInsert([
                        'knowledge_article_id' => $article->id, 'product_question_id' => $question->id,
                    ], [
                        'product_question_analysis_id' => $question->analysis?->id,
                        'evidence_role' => 'historical_example', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        // Retain reviewed versions and evidence; supersede with a reviewed revision.
    }
};
