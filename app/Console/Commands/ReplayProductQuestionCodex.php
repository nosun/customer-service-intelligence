<?php

namespace App\Console\Commands;

use App\Models\CommerceSite;
use App\Models\ProductQuestion;
use App\Services\ProductQuestions\Codex\Evidence;
use App\Services\ProductQuestions\Codex\Store;
use App\Services\ProductQuestions\Codex\Workflow;
use Illuminate\Console\Command;
use Throwable;

class ReplayProductQuestionCodex extends Command
{
    protected $signature = 'product-questions:codex-replay {question : Remote question ID} {--site=dressafford} {--guidance-file= : Case-specific operator guidance for this replay only}';

    protected $description = 'Replay one question through a single Codex session; save private evidence only, never change drafts or customer replies';

    public function handle(Evidence $evidence, Workflow $workflow, Store $store): int
    {
        $site = CommerceSite::where('site_key', $this->option('site'))->firstOrFail();
        $question = ProductQuestion::where('commerce_site_id', $site->id)->where('external_id', $this->argument('question'))->firstOrFail();
        $id = bin2hex(random_bytes(16));
        $files = $store->runStore($id);
        try {
            $input = $evidence->snapshot($question, true, true);
            if ($path = $this->option('guidance-file')) {
                if (! is_file($path) || ! is_readable($path) || filesize($path) > 10000) {
                    throw new \RuntimeException('Replay guidance must be a readable file of at most 10000 bytes.');
                }
                $guidance = trim(file_get_contents($path));
                if ($guidance === '' || ! mb_check_encoding($guidance, 'UTF-8')) {
                    throw new \RuntimeException('Replay guidance must contain UTF-8 text.');
                }
                $input['operator_guidance'] = ['text' => $guidance, 'source' => 'explicit_replay_operator_guidance', 'scope' => 'current_question_only'];
            }
            $input['input_hash'] = $evidence->fingerprint($input);
            $plan = $workflow->investigate($id, $input, replay: true);
            $result = ['id' => $id, 'mode' => 'replay', 'question_key' => $input['question_key'],
                'workflow_version' => Evidence::VERSION, 'disposition' => $plan['disposition'], 'independently_reviewed' => false,
                'input_hash' => $input['input_hash'], 'business_writes' => [], 'finished_at' => now()->toIso8601String()];
            $files->write('run', $result);
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $files->write('failure', ['type' => class_basename($e), 'reason' => $e instanceof \RuntimeException ? $e->getMessage() : 'Replay failed; inspect private logs.']);
            $this->error('Replay failed; private evidence: '.$id);

            return self::FAILURE;
        }
    }
}
