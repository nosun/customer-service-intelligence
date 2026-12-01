<?php

namespace App\Console\Commands;

use App\Models\ProductQuestionAgentRun;
use App\Services\ProductQuestions\Codex\Store;
use App\Services\ProductQuestions\Codex\Workflow;
use Illuminate\Console\Command;

class ProcessProductQuestionCodex extends Command
{
    protected $signature = 'product-questions:codex-process {--limit=3}';

    protected $description = 'Run one Codex session per product question; save drafts without publishing or notifying';

    public function handle(Workflow $workflow): int
    {
        if (config('qa_codex.engine') !== 'codex') {
            $this->line('Codex engine is disabled; no n8n or Codex work was started.');

            return self::SUCCESS;
        }
        try {
            $lease = app(Store::class)->lock();
            ProductQuestionAgentRun::where('status', 'running')->where('started_at', '<', now()->subMinutes(40))
                ->update(['status' => 'failed', 'finished_at' => now(),
                    'error_message' => 'Previous worker exited before completion; retained evidence will be retried within the attempt limit.']);
            flock($lease, LOCK_UN);
            fclose($lease);
        } catch (\RuntimeException) {
            $this->line('Codex worker is active; queued runs retained.');

            return self::SUCCESS;
        }
        $runs = ProductQuestionAgentRun::where(function ($query): void {
            $query->where('status', 'queued')->orWhere(fn ($retry) => $retry->where('status', 'failed')
                ->where('attempts', '<', config('qa_codex.max_attempts'))->where('updated_at', '<', now()->subMinutes(15)));
        })->orderBy('created_at')->limit(max(1, (int) $this->option('limit')))->get();
        foreach ($runs as $run) {
            try {
                $workflow->process($run);
            } catch (\Throwable) {
                $this->warn('Worker already occupied or unavailable; queued task retained.');
                break;
            }
        }
        $this->info('Processed '.count($runs).' Codex product-question run(s) in trial mode.');

        return self::SUCCESS;
    }
}
