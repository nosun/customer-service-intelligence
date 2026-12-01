<?php

namespace App\Console\Commands;

use App\Services\CustomerContacts\Investigation\CodexInvestigationWorkflow;
use App\Services\CustomerContacts\Investigation\InvestigationStore;
use Illuminate\Console\Command;
use Throwable;

class EvaluateContactInvestigation extends Command
{
    protected $signature = 'contacts:investigation-evaluate {--case=* : Synthetic case names; default all seven}
        {--repeats=1 : Independent real Codex runs per case (1 to 5)}';

    protected $description = 'Replay synthetic follow-up cases through real Codex and independent review, without production reads/writes';

    public function handle(): int
    {
        if (config('contact_investigation') === null) {
            config(['contact_investigation' => require config_path('contact_investigation.php')]);
        }
        $expectations = [
            'keep-all' => ['branches' => ['keep_all'], 'choices' => [101 => 'keep', 102 => 'keep']],
            'keep-one' => ['branches' => ['keep_one'], 'choices' => [101 => 'keep', 102 => 'cancel'], 'financial_followup' => true, 'allow_missing_finance' => true],
            'policy-question' => ['branches' => ['conditional', 'manual'], 'human' => true],
            'size-change' => ['branches' => ['change_spec', 'manual'], 'human' => true],
            // Routing label can describe the final keep-one choice; the prior policy/size/revocation history MUST retain human takeover.
            'withdrawn-choice' => ['branches' => ['keep_one', 'conditional', 'manual', 'change_spec'], 'choices' => [101 => 'keep', 102 => 'cancel'],
                'human' => true, 'superseded' => true, 'financial_followup' => true],
            'conditional' => ['branches' => ['conditional', 'manual'], 'human' => true],
            'thanks-only' => ['branches' => ['no_reply'], 'no_reply' => true],
        ];
        $cases = $this->option('case') ?: array_keys($expectations);
        $repeat = (string) $this->option('repeats');
        if (! ctype_digit($repeat) || (int) $repeat < 1 || (int) $repeat > 5 || array_diff($cases, array_keys($expectations)) !== []) {
            $this->error('Select known synthetic cases and 1–5 repeats.');

            return self::FAILURE;
        }
        $report = ['id' => 'evaluation-'.bin2hex(random_bytes(16)), 'started_at' => now()->toIso8601String(),
            'source' => 'synthetic', 'business_writes' => [], 'results' => []];
        $store = app(InvestigationStore::class);
        // Ensure the private root exists without holding a global lock across model calls.
        fclose($store->lock());
        foreach ($cases as $case) {
            for ($n = 1; $n <= (int) $repeat; $n++) {
                $this->info('Investigating synthetic '.$case.' #'.$n.' …');
                try {
                    $fixture = json_decode(file_get_contents(base_path('tests/fixtures/customer-contacts/followup/'.$case.'.json')), true, 64, JSON_THROW_ON_ERROR);
                    $run = app(CodexInvestigationWorkflow::class)->investigate('ebd20990101-1', $fixture);
                    $files = $store->runStore($run['id']);
                    $plan = $files->read('candidate');
                    $failures = [];
                    $allowedStatuses = isset($expectations[$case]['human']) || isset($expectations[$case]['allow_missing_finance'])
                        ? ['awaiting_approval', 'needs_evidence'] : ['awaiting_approval'];
                    if (! in_array($run['status'], $allowedStatuses, true)) {
                        $failures[] = 'runtime_or_review_'.$run['status'];
                    }
                    if ($plan === null || ! in_array($plan['branch'], $expectations[$case]['branches'], true)) {
                        $failures[] = 'unexpected_branch';
                    }
                    foreach ($expectations[$case]['choices'] ?? [] as $id => $decision) {
                        if ((collect($plan['customer_decisions'] ?? [])->firstWhere('item_id', $id)['decision'] ?? null) !== $decision) {
                            $failures[] = 'item_'.$id.'_decision';
                        }
                    }
                    if (($expectations[$case]['human'] ?? false) && ! $run['human_takeover']) {
                        $failures[] = 'missing_human_takeover';
                    }
                    if (($expectations[$case]['superseded'] ?? false) && empty($plan['superseded_requests'])) {
                        $failures[] = 'withdrawn_request_not_recorded';
                    }
                    if (($expectations[$case]['financial_followup'] ?? false) && data_get($plan, 'refund_followup.needed') !== true) {
                        $failures[] = 'missing_financial_followup';
                    }
                    if (($expectations[$case]['no_reply'] ?? false) && data_get($plan, 'reply.mode') !== 'no_reply') {
                        $failures[] = 'unnecessary_reply';
                    }
                    if ($run['business_writes'] !== []) {
                        $failures[] = 'unexpected_business_write';
                    }
                    $row = ['case' => $case, 'repeat' => $n, 'run_id' => $run['id'], 'run_status' => $run['status'],
                        'branch' => $plan['branch'] ?? null, 'passed' => $failures === [], 'failures' => $failures];
                } catch (Throwable $e) {
                    $row = ['case' => $case, 'repeat' => $n, 'passed' => false, 'failures' => ['execution_'.class_basename($e)]];
                }
                $report['results'][] = $row;
                $store->write($report['id'], $report);
                $this->line(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            }
        }
        $report['finished_at'] = now()->toIso8601String();
        $report['passed'] = collect($report['results'])->every(fn ($r) => $r['passed']);
        $report['limitation'] = 'Synthetic replay checks routing and plan invariants; this is not production acceptance or proof of full conversation-quality equivalence.';
        $store->write($report['id'], $report);
        $this->line('Private report: '.$store->directory().'/'.$report['id'].'.json');

        return $report['passed'] ? self::SUCCESS : self::FAILURE;
    }
}
