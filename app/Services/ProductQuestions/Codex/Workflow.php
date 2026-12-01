<?php

namespace App\Services\ProductQuestions\Codex;

use App\Models\ProductQuestion;
use App\Models\ProductQuestionAgentRun;
use App\Models\ProductQuestionDraft;
use App\Support\JsonValue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class Workflow
{
    public function __construct(private readonly Store $store, private readonly Evidence $evidence,
        private readonly Runner $runner, private readonly Contract $contract) {}

    public function enqueue(ProductQuestion $question, bool $force = false): ProductQuestionAgentRun
    {
        $this->evidence->assertScope($question);
        $input = $this->evidence->snapshot($question);
        $hash = $this->evidence->fingerprint($input);
        try {
            return DB::transaction(function () use ($question, $force, $hash, $input): ProductQuestionAgentRun {
                $active = ProductQuestionAgentRun::where('product_question_id', $question->id)
                    ->whereIn('status', ['queued', 'running'])->latest('created_at')->first();
                if ($active) {
                    return $active;
                }
                if (! $force) {
                    $existing = ProductQuestionAgentRun::where('product_question_id', $question->id)
                        ->where('input_hash', $hash)->whereNotIn('status', ['stale', 'superseded'])->latest('created_at')->first();
                    if ($existing) {
                        $live = collect($existing->candidate['intents'] ?? [])->intersect(['ask_delivery_time', 'ask_shipping_options', 'ask_in_stock', 'ask_restock'])->isNotEmpty();
                        if (! $live || ! in_array($existing->status, ['review_ready', 'needs_confirmation'], true)
                            || $existing->finished_at?->gt(now()->subHours(4))) {
                            $existing->touch(); // Rotate periodic checks; unchanged old cases must not starve newer questions.

                            return $existing;
                        }
                    }
                }

                return ProductQuestionAgentRun::create(['id' => bin2hex(random_bytes(16)),
                    'product_question_id' => $question->id, 'status' => 'queued', 'input_hash' => $hash, 'input_snapshot' => $input]);
            });
        } catch (QueryException $e) {
            // The partial unique index serializes racing web/scheduler enqueues without
            // giving the web process access to the worker's private evidence directory.
            $active = ProductQuestionAgentRun::where('product_question_id', $question->id)
                ->whereIn('status', ['queued', 'running'])->first();
            if ($active) {
                return $active;
            }
            throw $e;
        }
    }

    /** One agent owns understanding, investigation, writing and its own final edit. */
    public function investigate(string $id, array $input, bool $replay = false, int $attempt = 1): array
    {
        $files = $this->store->runStore($id);
        $files->write('input', $input);
        $files->write('investigator-evidence-prior-'.$attempt, $files->read('investigator-evidence') ?? []);
        $files->write('investigator-evidence', []);
        $prompt = file_get_contents(resource_path('agents/qa-codex/investigate.md'))
            ."\nQUESTION_KEY: ".$input['question_key']."\nINPUT_HASH: ".$input['input_hash'];
        if ($replay) {
            $prompt .= "\nREPLAY ONLY: answer the original question using current facts and case guidance, ignoring its answered status. Never mutate business records.";
        }
        $plan = $this->runner->run($id, 'investigator', Contract::planSchema(), $prompt, $attempt);
        $files->write('candidate', $plan);
        $this->contract->plan($plan, $input, $files->read('investigator-evidence') ?? []);
        // This is a program check, not an independent model verdict or human approval.
        $files->write('review', ['mode' => 'application_validation', 'independently_reviewed' => false,
            'candidate_hash' => Store::hash($plan), 'status' => 'validated']);

        return $plan;
    }

    public function process(ProductQuestionAgentRun $run): ProductQuestionAgentRun
    {
        $lock = $this->store->lock(); // One bounded local worker, no overlapping model sessions.
        $files = $this->store->runStore($run->id);
        try {
            $run->refresh();
            if (! in_array($run->status, ['queued', 'failed'], true) || $run->attempts >= config('qa_codex.max_attempts')) {
                return $run;
            }
            $hasNewerRun = ProductQuestionAgentRun::where('product_question_id', $run->product_question_id)
                ->where('id', '!=', $run->id)
                ->where('created_at', '>', $run->created_at)
                ->whereIn('status', ['queued', 'running', 'review_ready', 'needs_confirmation', 'completed'])
                ->exists();
            if ($hasNewerRun) {
                $run->update(['status' => 'superseded', 'error_message' => 'A newer Codex run already owns this question; retained evidence was not retried.', 'finished_at' => now()]);

                return $run;
            }
            $run->update(['status' => 'running', 'attempts' => $run->attempts + 1,
                'started_at' => now(), 'finished_at' => null, 'error_message' => null]);
            $question = $run->question()->with('site')->firstOrFail();
            $input = $this->evidence->snapshot($question, true);
            if ($run->input_snapshot['question']['question'] !== $input['question']['question']
                || $run->input_snapshot['question']['sn'] !== $input['question']['sn']
                || ! JsonValue::equals($run->input_snapshot['operator_guidance'], $input['operator_guidance'])) {
                $run->update(['status' => 'stale', 'error_message' => 'Question or operator guidance changed before investigation.', 'finished_at' => now()]);

                return $run;
            }
            $input['input_hash'] = $this->evidence->fingerprint($input);
            $run->update(['input_hash' => $input['input_hash'], 'input_snapshot' => $input]);
            $files->write('input', $input);
            $files->write('run', ['id' => $run->id, 'mode' => 'trial', 'question_key' => $input['question_key'],
                'started_at' => now()->toIso8601String(), 'business_writes' => []]);
            // Use the old retry slot so recovery cannot overwrite a retained v1 session.
            $phaseAttempt = $run->attempts === 1 ? 1 : 3;
            $plan = $this->investigate($run->id, $input, attempt: $phaseAttempt);
            $review = $files->read('review');
            $fresh = $this->evidence->snapshot($question->fresh(), true);
            if ($this->evidence->fingerprint($fresh) !== $input['input_hash']) {
                $run->update(['status' => 'stale', 'candidate' => $plan, 'review' => $review,
                    'error_message' => 'Business facts, question, guidance or policy changed during investigation. Rerun with current evidence.', 'finished_at' => now()]);

                return $run;
            }
            $ready = $plan['disposition'] === 'answerable';
            $questions = array_values(array_unique($plan['confirmation_questions']));
            $status = $ready ? 'review_ready' : ($plan['disposition'] === 'needs_confirmation' ? 'needs_confirmation' : 'failed');
            $runtime = $files->read('investigator-attempt-'.$phaseAttempt.'-runtime') ?? [];
            DB::transaction(function () use ($run, $plan, $review, $input, $files, $ready, $questions, $status, $runtime): void {
                $draft = ProductQuestionDraft::create([
                    'product_question_id' => $run->product_question_id, 'status' => $ready ? 'generated' : 'blocked',
                    'provider' => 'codex-cli', 'model' => $runtime['model'] ?? 'cli-default', 'prompt_version' => Evidence::VERSION,
                    'intents' => $plan['intents'], 'knowledge_article_ids' => array_values(array_unique(array_column(array_column(
                        array_filter($files->read('investigator-evidence') ?? [], fn ($e) => $e['ok'] && $e['tool'] === 'read_policy'), 'data'), 'id'))),
                    'facts' => ['site' => $input['site'], 'product' => $input['product'], 'operator_guidance' => $input['operator_guidance']],
                    'fact_sources' => array_map(fn ($e) => array_intersect_key($e, array_flip(['ref', 'tool', 'captured_at', 'hash', 'ok'])),
                        $files->read('investigator-evidence') ?? []),
                    'missing_facts' => $questions, 'safety_flags' => $plan['technical_issues'],
                    'customer_language' => $plan['customer_language'], 'answer_en' => $plan['answer_en'],
                    'answer_localized' => trim($plan['answer_localized']) === '' ? null : $plan['answer_localized'],
                    'recommended_visible' => $plan['recommended_visible'], 'requires_human_review' => true, 'confidence' => null,
                    'input_hash' => $input['input_hash'], 'usage' => ['codex' => ['run_id' => $run->id,
                        'answer_zh' => $plan['answer_zh'], 'review' => $review, 'pipeline' => 'single_agent',
                        'auto_publish_candidate' => false, 'mode' => 'trial']],
                    'generated_at' => now(),
                ]);
                $run->update(['product_question_draft_id' => $draft->id, 'status' => $status,
                    'candidate' => $plan, 'review' => $review, 'confirmation_questions' => $questions,
                    'error_message' => $status === 'failed' ? 'Essential evidence could not be retrieved; inspect the retained draft and private evidence.' : null,
                    'finished_at' => now()]);
            });

            return $run;
        } catch (Throwable $e) {
            $question = $run->question()->first();
            $invalid = $question && (! $question->remote_present || $question->reply_status !== 'unanswered' || (int) $question->status !== 1);
            $files->write('failure-attempt-'.$run->attempts, ['type' => class_basename($e),
                'reason' => $e instanceof RuntimeException ? $e->getMessage() : 'Investigation failed; inspect private logs.',
                'finished_at' => now()->toIso8601String(), 'business_writes' => []]);
            $run->update(['status' => $invalid ? 'superseded' : 'failed',
                'error_message' => $invalid ? 'Question has already been answered, closed or removed.' : 'Codex investigation failed; evidence retained. No customer action was executed.',
                'finished_at' => now()]);

            return $run;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
