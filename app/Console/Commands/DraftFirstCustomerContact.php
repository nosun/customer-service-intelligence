<?php

namespace App\Console\Commands;

use App\Services\CustomerContacts\FirstContactAgentDraft;
use App\Services\CustomerContacts\FirstContactEvidence;
use App\Services\CustomerContacts\FirstContactPolicy;
use App\Services\CustomerContacts\Investigation\InvestigationStore;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class DraftFirstCustomerContact extends Command
{
    protected $signature = 'contacts:draft-first {order?} {--replay= : Local facts/communication JSON; no production reads or writes} {--show= : Saved draft run ID}';

    protected $description = 'Investigate and independently review a first-contact email with Codex CLI; NEVER sends or edits a ticket';

    public function handle(): int
    {
        foreach (['first_contact', 'customer_contacts', 'gmail', 'contact_investigation'] as $key) {
            if (config($key) === null) {
                config([$key => require config_path($key.'.php')]);
            }
        }
        try {
            if ($id = $this->option('show')) {
                $files = app(InvestigationStore::class)->runStore($id);
                $result = ['run' => $files->read('run'), 'candidate' => $files->read('candidate'), 'review' => $files->read('review')];
            } else {
                $path = $this->option('replay');
                if ($path) {
                    if (! is_file($path) || filesize($path) > 2000000) {
                        throw new RuntimeException('Replay file is missing or too large.');
                    }
                    $input = json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                    $facts = $input['facts'];
                    $communication = $input['communication'];
                    if ($this->argument('order') && $this->argument('order') !== data_get($facts, 'order.order_no')) {
                        throw new RuntimeException('Replay order differs from selected order.');
                    }
                } else {
                    $order = (string) $this->argument('order');
                    InvestigationStore::assertOrder($order);
                    $evidence = app(FirstContactEvidence::class);
                    $facts = $evidence->facts($order);
                    $communication = $evidence->communication($facts);
                }
                $assessment = app(FirstContactPolicy::class)->assess($facts);
                if ($assessment['decision'] !== 'send') {
                    throw new RuntimeException('Not eligible for a new automatic first letter: '.$assessment['reason']);
                }
                $mail = app(FirstContactAgentDraft::class)->draft($facts, $assessment, $communication, (bool) $path);
                $files = app(InvestigationStore::class)->runStore($mail['draft_run_id']);
                $result = ['run_id' => $mail['draft_run_id'], 'subject' => $mail['subject'], 'candidate' => $files->read('candidate'),
                    'review' => $files->read('review'), 'sent' => false, 'business_writes' => []];
            }
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
