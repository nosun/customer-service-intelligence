<?php

namespace App\Console\Commands;

use App\Models\ProductQuestionAgentRun;
use App\Services\ProductQuestions\Codex\Store;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReportProductQuestionCodexTrial extends Command
{
    protected $signature = 'product-questions:codex-trial-report {--days=7}';

    protected $description = 'Report distinct trial questions, outcomes, real human confirmations and observed model usage';

    public function handle(Store $store): int
    {
        $since = now()->subDays(max(1, min(90, (int) $this->option('days'))));
        $runs = ProductQuestionAgentRun::where('created_at', '>=', $since)->orderBy('created_at')->get();
        $latest = $runs->keyBy('product_question_id');
        $tokens = ['input_tokens' => 0, 'output_tokens' => 0, 'cached_input_tokens' => 0];
        $sessions = 0;
        foreach ($runs as $run) {
            foreach (glob($store->directory().'/'.$run->id.'/*-events.jsonl') ?: [] as $path) {
                $file = fopen($path, 'r');
                if (! $file) {
                    continue;
                }
                fseek($file, max(0, filesize($path) - 16384));
                $tail = stream_get_contents($file);
                fclose($file);
                foreach (array_reverse(explode("\n", $tail)) as $line) {
                    $event = json_decode($line, true);
                    if (($event['type'] ?? '') !== 'turn.completed' || ! is_array($event['usage'] ?? null)) {
                        continue;
                    }
                    $sessions++;
                    foreach ($tokens as $key => $unused) {
                        $tokens[$key] += (int) ($event['usage'][$key] ?? 0);
                    }
                    break;
                }
            }
        }
        $feedback = DB::table('product_question_draft_feedback as f')->join('product_question_drafts as d', 'd.id', '=', 'f.product_question_draft_id')
            ->where('d.provider', 'codex-cli')->where('f.status', 'confirmed')->where('f.confirmed_at', '>=', $since)
            ->get(['f.product_question_id', 'f.text_diff']);
        $durations = $runs->filter(fn ($r) => $r->started_at && $r->finished_at)
            ->map(fn ($r) => abs($r->finished_at->getTimestamp() - $r->started_at->getTimestamp()));
        $report = ['generated_at' => now()->toIso8601String(), 'since' => $since->toIso8601String(), 'mode' => 'trial',
            'distinct_questions' => $latest->count(), 'investigation_runs' => $runs->count(),
            'latest_status_counts' => $latest->countBy('status')->all(),
            'human_confirmed_questions' => $feedback->unique('product_question_id')->count(),
            'human_confirmed_feedback_events' => $feedback->count(),
            'human_edited_feedback_events' => $feedback->filter(fn ($f) => (json_decode($f->text_diff ?: '{}', true)['kind'] ?? '') === 'edited')->count(),
            'median_completed_run_seconds' => $durations->isEmpty() ? null : $durations->median(),
            'model_sessions_with_usage' => $sessions, 'observed_tokens' => $tokens,
            'metrics_note' => 'Distinct questions, model runs and actual human feedback have separate denominators. Edits include formatting; no semantic acceptance rate is inferred. Explicit replay files are excluded. No token-to-currency estimate or automated publication is implied.'];
        $path = storage_path('app/qa-automation/codex-trial-latest.json');
        $tmp = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        file_put_contents($tmp, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        chmod($tmp, 0640);
        rename($tmp, $path);
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
