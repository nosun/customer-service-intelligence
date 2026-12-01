<?php

namespace App\Console\Commands;

use App\Services\CustomerContacts\Investigation\CodexInvestigationWorkflow;
use App\Services\CustomerContacts\Investigation\InvestigationStore;
use Illuminate\Console\Command;
use Throwable;

class InvestigateCustomerContact extends Command
{
    protected $signature = 'contacts:investigate {order? : dad/ebd order number}
        {--replay= : Private JSON evidence fixture; no production reads or writes}
        {--contact= : Explicit matching multi-dress contact ID}
        {--thread= : Explicit matching HelpDesk original thread ID}
        {--refresh : Investigate again even if the live evidence and runtime are unchanged}
        {--show= : Read the plan and review of an existing run without invoking Codex}';

    protected $description = 'Investigate multi-dress follow-up using Codex CLI; prepare a reviewed plan, never execute business writes';

    public function handle(): int
    {
        if (config('contact_investigation') === null) {
            config(['contact_investigation' => require config_path('contact_investigation.php')]);
        }
        foreach (['first_contact', 'customer_contacts', 'gmail'] as $key) {
            if (config($key) === null) {
                config([$key => require config_path($key.'.php')]);
            }
        }
        try {
            if ($id = $this->option('show')) {
                if (! preg_match('/\A[a-f0-9]{32}\z/', $id) || ! is_dir(config('contact_investigation.directory').'/'.$id)) {
                    throw new \RuntimeException('Unknown investigation run.');
                }
                $files = app(InvestigationStore::class)->runStore($id);
                $this->line(json_encode(['run' => $files->read('run'), 'plan' => $files->read('candidate'),
                    'review' => $files->read('review')], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            $fixture = null;
            if ($path = $this->option('replay')) {
                if (! is_file($path) || filesize($path) > 10000000) {
                    throw new \RuntimeException('Invalid replay fixture.');
                }
                $fixture = json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
            }
            $order = (string) $this->argument('order');
            $contact = $this->option('contact');
            if ($contact !== null && (! ctype_digit($contact) || (int) $contact < 1)) {
                throw new \RuntimeException('Invalid contact ID.');
            }
            $run = app(CodexInvestigationWorkflow::class)->investigate($order, $fixture,
                $contact === null ? null : (int) $contact, $this->option('thread'), (bool) $this->option('refresh'));
            $this->line(json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return in_array($run['status'], ['awaiting_approval', 'reused'], true) ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('Investigation rejected. Check scope, configuration and private evidence; no business action was executed.');

            return self::FAILURE;
        }
    }
}
