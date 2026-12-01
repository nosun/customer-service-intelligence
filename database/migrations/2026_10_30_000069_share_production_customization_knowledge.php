<?php

use App\Models\CommerceSite;
use App\Models\KnowledgeArticle;
use App\Models\ProductQuestion;
use App\Services\ProductQuestions\KnowledgeArticleVersionPublisher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $pack = json_decode(file_get_contents(resource_path('data/shared-production-customization-knowledge-v2.json')), true, 512, JSON_THROW_ON_ERROR);
        $corpus = json_decode(file_get_contents(resource_path('data/shared-production-customization-research-20261030-b2.json')), true, 512, JSON_THROW_ON_ERROR);
        $records = array_column($corpus['records'], null, 'id');
        DB::transaction(function () use ($pack, $records): void {
            $publisher = app(KnowledgeArticleVersionPublisher::class);
            $site = CommerceSite::where('site_key', 'dorriswedding')->first();
            foreach ($pack['articles'] as $entry) {
                $article = KnowledgeArticle::firstOrCreate(['key' => $entry['key']], [
                    ...$entry['content'], 'status' => $entry['status'], 'version' => 1,
                ]);
                if ($entry['status'] === 'verified' && $article->version === 1) {
                    // Preserve the original DorrisWedding snapshot and existing evidence.
                    $article->versions()->firstOrCreate(['version' => 1], [
                        'status' => 'published', 'snapshot' => $publisher->snapshot($article),
                        'reviewed_at' => $article->reviewed_at, 'published_at' => $article->reviewed_at,
                    ]);
                    $article->update([
                        ...$entry['content'], 'version' => 2, 'status' => 'verified',
                        'reviewed_at' => now(),
                    ]);
                    $article->versions()->create([
                        'version' => 2, 'status' => 'published', 'snapshot' => $publisher->snapshot($article),
                        'change_summary' => '按用户确认共享三站生产能力；第二批补充部位、对象、原款与修改的解释边界，不扩大发布历史个案能力。',
                        'reviewed_at' => now(), 'published_at' => now(),
                    ]);
                } elseif ($entry['status'] === 'observed') {
                    $article->versions()->firstOrCreate(['version' => $article->version], [
                        'status' => 'draft', 'snapshot' => $publisher->snapshot($article),
                        'change_summary' => '第二批历史边界观察；未经确认的细节、费用、期限不授权自动回复。',
                    ]);
                }
                if ($site === null) {
                    continue;
                }
                foreach ($entry['additional_evidence_question_ids'] as $sourceId) {
                    $record = $records[$sourceId];
                    if ($record['split'] !== 'exploration') {
                        throw new RuntimeException('Holdout evidence cannot enter synthesized knowledge.');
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
        // Keep reviewed versions; revert via a new reviewed version, never erase history.
    }
};
