<?php

namespace App\Console\Commands;

use App\Models\CommerceSite;
use App\Models\ProductQuestion;
use App\Services\ProductQuestions\Codex\Evidence;
use App\Services\ProductQuestions\Codex\Workflow;
use Illuminate\Console\Command;

class QueueProductQuestionCodex extends Command
{
    protected $signature = 'product-questions:codex-queue {--site=*} {--limit=10}';

    protected $description = 'Queue scoped unanswered product questions for the Codex investigation trial';

    public function handle(Workflow $workflow): int
    {
        if (config('qa_codex.engine') !== 'codex') {
            $this->line('Codex engine is disabled; no questions were queued.');

            return self::SUCCESS;
        }
        $sites = $this->option('site') ?: config('qa_codex.sites');
        $failures = 0;
        foreach ($sites as $key) {
            $site = CommerceSite::where('site_key', $key)->where('enabled', true)->first();
            if (! $site) {
                $this->warn("Unknown or disabled site: {$key}");

                continue;
            }
            $questions = ProductQuestion::withMax('agentRuns as agent_checked_at', 'updated_at')
                ->where('commerce_site_id', $site->id)->where('remote_present', true)
                ->where('status', 1)->where('reply_status', 'unanswered')->where('name', '!=', '__CSI_N8N_REPLAY__')
                ->whereNotNull('remote_created_at')->where('remote_created_at', '>=', config('qa_codex.new_questions_since'))
                ->orderBy('agent_checked_at')->orderBy('remote_created_at')->limit(max(1, (int) $this->option('limit')))->get();
            foreach ($questions as $question) {
                try {
                    app(Evidence::class)->snapshot($question, true);
                    $workflow->enqueue($question);
                } catch (\Throwable $e) {
                    $failures++;
                    $this->warn("{$key} #{$question->external_id}: not queued ({$e->getMessage()})");
                }
            }
            $this->line("{$key}: considered ".count($questions).' question(s).');
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
