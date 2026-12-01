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
        $pack = json_decode(file_get_contents(resource_path('data/shared-photo-color-fabric-principles-v1.json')), true, 512, JSON_THROW_ON_ERROR);
        $corpus = json_decode(file_get_contents(resource_path('data/dorriswedding-photo-color-fabric-research-20261030-b2.json')), true, 512, JSON_THROW_ON_ERROR);
        $records = array_column($corpus['records'], null, 'id');

        DB::transaction(function () use ($pack, $records): void {
            $site = CommerceSite::where('site_key', 'dorriswedding')->first();
            foreach ($pack['articles'] as $entry) {
                foreach ($entry['evidence_question_ids'] as $id) {
                    $record = $records[$id] ?? null;
                    if ($record === null || empty($record['review'])
                        || ! hash_equals($record['source_hash'], hash('sha256', $record['question']."\n".$record['answer']))) {
                        throw new RuntimeException('Photo/color principles require reviewed, unchanged source records.');
                    }
                    foreach ($record['review']['exact_quotes'] as $quote) {
                        if ($quote === '' || ! str_contains($record['answer'], $quote)) {
                            throw new RuntimeException('Historical evidence quotes must be verbatim.');
                        }
                    }
                }

                $article = KnowledgeArticle::firstOrCreate(['key' => $entry['key']], [
                    ...$entry['content'], 'status' => $entry['status'], 'version' => 1, 'reviewed_at' => now(),
                ]);
                // Re-running must preserve subsequent reviewed edits, scope and bindings.
                if ($article->wasRecentlyCreated) {
                    $article->versions()->create([
                        'version' => 1, 'status' => 'published',
                        'snapshot' => app(KnowledgeArticleVersionPublisher::class)->snapshot($article),
                        'change_summary' => '两批照片/颜色/面料历史归纳为证据处理原则；不新增商品事实、材料供应或商业政策。',
                        'reviewed_at' => now(), 'published_at' => now(),
                    ]);
                    // Wildcard process guidance must coexist with specific color/swatch policies.
                    foreach ($entry['intents'] as $intent) {
                        app(KnowledgeResolver::class)->bind($article, 'product_question', $intent, priority: 100);
                    }
                }
                if ($site === null) {
                    continue;
                }
                foreach ($entry['evidence_question_ids'] as $id) {
                    $record = $records[$id];
                    $question = ProductQuestion::withoutReplay()->where('commerce_site_id', $site->id)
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
        // Retain published knowledge and provenance; supersede with a reviewed version.
    }
};
