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
        $pack = json_decode(file_get_contents(resource_path('data/dorriswedding-customization-knowledge-v1.json')), true, 512, JSON_THROW_ON_ERROR);
        $corpus = json_decode(file_get_contents(resource_path('data/dorriswedding-customization-research-20261030.json')), true, 512, JSON_THROW_ON_ERROR);
        $records = array_column($corpus['records'], null, 'id');

        DB::transaction(function () use ($pack, $records): void {
            $site = CommerceSite::where('site_key', 'dorriswedding')->first();
            foreach ($pack['articles'] as $entry) {
                // Only the owner's explicit confirmation authorizes verified rules.
                // Model/history-only findings remain observed and have no runtime binding.
                $article = KnowledgeArticle::firstOrCreate(['key' => $entry['key']], [
                    ...$entry['content'],
                    'status' => $entry['status'],
                    'version' => 1,
                    'reviewed_at' => $entry['status'] === 'verified' ? now() : null,
                ]);
                foreach ($entry['intents'] as $intent) {
                    $article->bindings()->firstOrCreate([
                        'consumer' => 'product_question',
                        'intent_key' => $intent,
                        'usage' => 'draft',
                    ], ['priority' => 200, 'enabled' => true]);
                }
                $article->versions()->firstOrCreate(['version' => $article->version], [
                    'status' => $article->status === 'verified' ? 'published' : 'draft',
                    'snapshot' => app(KnowledgeArticleVersionPublisher::class)->snapshot($article),
                    'change_summary' => $entry['status'] === 'verified'
                        ? '按业务负责人确认发布 DorrisWedding 修改规则；48 条历史回答仅作观察证据，保留材料、费用和售后边界。'
                        : '保留历史费用、售后和答复错配等观察，不授权自动回复。',
                    'reviewed_at' => $article->reviewed_at,
                    'published_at' => $article->status === 'verified' ? now() : null,
                ]);

                if ($site === null) {
                    continue;
                }
                foreach ($entry['evidence_question_ids'] as $snapshotId) {
                    $record = $records[$snapshotId];
                    // Local primary keys differ between installations. Resolve source identity.
                    $question = ProductQuestion::where('commerce_site_id', $site->id)
                        ->where('external_id', $record['external_id'])
                        ->where('sn', $record['sn'])->first();
                    if ($question === null) {
                        continue;
                    }
                    DB::table('product_question_strategy_evidence')->updateOrInsert([
                        'knowledge_article_id' => $article->id,
                        'product_question_id' => $question->id,
                    ], [
                        'product_question_analysis_id' => $question->analysis?->id,
                        'evidence_role' => 'historical_example',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        // Keep reviewed knowledge and its history; supersede it with a new reviewed version.
    }
};
