<?php

namespace App\Console\Commands;

use App\Models\CommerceSite;
use App\Models\ProductQuestion;
use App\Models\ProductQuestionAgentRun;
use App\Services\ProductQuestions\Codex\Evidence;
use App\Services\TradeManager\ProductQuestionSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Throwable;

class RunProductQuestionCodexCycle extends Command
{
    protected $signature = 'product-questions:codex-cycle';

    protected $description = 'Run a scheduled Codex QA trial under the existing scheduler lock, with no n8n or customer writes';

    public function handle(ProductQuestionSyncService $sync): int
    {
        if (config('qa_codex.engine') !== 'codex') {
            $this->error('Codex trial is not enabled.');

            return self::FAILURE;
        }
        $dir = (string) getenv('CSI_QA_RUN_DIR');
        $base = storage_path('app/qa-automation');
        $owner = json_decode(file_get_contents($base.'/run.lock/owner.json'), true, 64, JSON_THROW_ON_ERROR);
        if (! $dir || ! str_starts_with(realpath($dir) ?: '', $base.'/')
            || ! hash_equals($owner['owner_token'], (string) getenv('CSI_QA_OWNER_TOKEN'))
            || realpath(base_path($owner['run_dir'])) !== realpath($dir)) {
            throw new RuntimeException('Scheduled QA ownership mismatch.');
        }
        $write = function (string $path, array $data): void {
            $tmp = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
            file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            chmod($tmp, 0600);
            rename($tmp, $path);
        };
        $report = json_decode(file_get_contents($dir.'/run.json'), true, 64, JSON_THROW_ON_ERROR);
        $summary = [];
        $successfulSites = [];
        foreach (config('qa_codex.sites') as $key) {
            try {
                $site = CommerceSite::where('enabled', true)->where('site_key', $key)->firstOrFail();
                $result = $sync->sync($site, full: true);
                $summary[$key] = ['sync_status' => 'completed', 'sync_run_id' => $result['run_id'],
                    'scanned' => $result['records_seen'], 'ready_for_user_review' => 0];
                $successfulSites[] = $key;
            } catch (Throwable $e) {
                $summary[$key] = ['sync_status' => 'failed', 'error_category' => class_basename($e), 'ready_for_user_review' => 0];
            }
        }
        foreach ($successfulSites as $key) {
            $queued = Artisan::call('product-questions:codex-queue', ['--site' => [$key], '--limit' => 10]);
            $summary[$key]['queue_status'] = $queued === 0 ? 'completed' : 'failed';
        }
        Artisan::call('product-questions:codex-process', ['--limit' => 2]);
        ProductQuestionAgentRun::whereIn('status', ['queued', 'review_ready', 'needs_confirmation', 'failed', 'stale'])
            ->whereHas('question', fn ($query) => $query->where('reply_status', '!=', 'unanswered')
                ->orWhere('status', '!=', 1)->orWhere('remote_present', false))
            ->update(['status' => 'superseded']);
        $rows = [];
        foreach ($successfulSites as $key) {
            $site = CommerceSite::where('site_key', $key)->firstOrFail();
            $questions = ProductQuestion::where('commerce_site_id', $site->id)->where('remote_present', true)
                ->where('status', 1)->where('reply_status', 'unanswered')->where('name', '!=', '__CSI_N8N_REPLAY__')
                ->where('remote_created_at', '>=', config('qa_codex.new_questions_since'))->get();
            $summary[$key]['eligible_new_pending'] = $questions->count();
            foreach ($questions as $q) {
                $run = $q->agentRuns()->latest('created_at')->first();
                if (! $run) {
                    continue;
                }
                $summary[$key][$run->status] = ($summary[$key][$run->status] ?? 0) + 1;
                if ($run->status === 'review_ready') {
                    $summary[$key]['ready_for_user_review']++;
                }
                $rows[] = ['site_key' => $key, 'external_id' => $q->external_id, 'run_id' => $run->id,
                    'draft_id' => $run->product_question_draft_id, 'input_hash' => $run->input_hash,
                    'status' => $run->status, 'confirmation_questions' => $run->confirmation_questions,
                    'review' => $run->review, 'human_approval_recorded' => false];
            }
        }
        $state = json_decode(file_get_contents($base.'/state.json'), true, 512, JSON_THROW_ON_ERROR);
        if (($state['scope']['mode'] ?? '') !== 'new_only' || ($state['scope']['new_questions_since'] ?? '') !== config('qa_codex.new_questions_since')) {
            throw new RuntimeException('Fixed new-question scope changed.');
        }
        $state['codex_trial'] = ['workflow' => Evidence::VERSION, 'mode' => 'trial', 'last_run' => $dir,
            'last_summary' => $summary, 'questions' => $rows, 'human_approval_required' => true];
        $state['active_pipeline'] = ['engine' => 'codex', 'version' => Evidence::VERSION, 'mode' => 'trial'];
        $state['last_run_summary'] = $summary;
        $state['last_notification_decision'] = 'DISABLED_BY_USER';
        $state['last_operation'] = 'codex_trial_cycle';
        $state['last_run'] = $dir;
        $state['last_run_finished_at'] = now()->toIso8601String();
        $report['status'] = collect($summary)->contains(fn ($s) => ($s['sync_status'] ?? '') !== 'completed' || ($s['queue_status'] ?? '') !== 'completed' || ($s['failed'] ?? 0) > 0)
            ? 'completed_with_failures' : 'completed';
        $report['finished_at'] = $state['last_run_finished_at'];
        $report['scope'] = $state['scope'];
        $report['workflow'] = ['engine' => 'codex', 'version' => Evidence::VERSION, 'mode' => 'trial'];
        $report['summary'] = $summary;
        $report['notification_decision'] = 'DISABLED_BY_USER';
        $report['customer_actions'] = [];
        $write($dir.'/reviews.json', $rows);
        $write($dir.'/run.json', $report);
        $write($base.'/state.json', $state);
        $lines = ['# Codex 商品问答试运行', '', '本轮由单个 Codex 会话按需查阅资料并拟回复，仅保存草稿，等待人工审核发布。', '',
            '工作流：'.Evidence::VERSION, '', '| 站点 | 同步 | 待回复 | 可审核 | 待业务确认 |', '|---|---|---:|---:|---:|'];
        foreach ($summary as $key => $s) {
            $lines[] = '| '.$key.' | '.$s['sync_status'].' | '.($s['eligible_new_pending'] ?? '—').' | '.($s['ready_for_user_review'] ?? 0).' | '.($s['needs_confirmation'] ?? 0).' |';
        }
        foreach ($rows as $row) {
            $run = ProductQuestionAgentRun::find($row['run_id']);
            $q = $run->question;
            $lines[] = "\n## {$row['site_key']} #{$row['external_id']}\n\n".'后台：https://csi.test/admin/product-questions/'.$q->external_id.'?site_id='.$q->commerce_site_id
                ."\n\n状态：{$run->status}\n\n原问题：\n\n".$q->question."\n\n候选答案：\n\n".($run->candidate['answer_en'] ?? '尚未完成')
                ."\n\n中文对照：\n\n".($run->candidate['answer_zh'] ?? '—')."\n\n待确认：".implode('；', $run->confirmation_questions ?? []);
        }
        file_put_contents($dir.'/review.md', implode("\n", $lines)."\n");
        chmod($dir.'/review.md', 0600);
        file_put_contents($dir.'/agent-summary.md', "Codex QA trial completed; inspect review.md. Customer actions: none.\n");
        chmod($dir.'/agent-summary.md', 0600);
        Artisan::call('product-questions:codex-trial-report');
        $this->info('Codex QA trial report saved. No n8n or customer writes.');

        return self::SUCCESS;
    }
}
