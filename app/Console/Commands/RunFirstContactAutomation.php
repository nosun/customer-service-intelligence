<?php

namespace App\Console\Commands;

use App\Services\CustomerContacts\FirstContactAutomation;
use Illuminate\Console\Command;
use Throwable;

class RunFirstContactAutomation extends Command
{
    protected $signature = 'contacts:first-round-run {--execute : Execute the standing-authorized first letters and internal records} {--order= : Only process this order after the complete candidate scan}';

    protected $description = 'Hourly Seawave multi-dress / event-before-ETA first letters; default is read-only dry run';

    public function handle(): int
    {
        $this->runtimeConfiguration();
        try {
            $report = app(FirstContactAutomation::class)->run((bool) $this->option('execute'), $this->option('order'));
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return ($report['errors'] || ($report['notifications']['pending'] ?? 0)) ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $this->error(json_encode(['state' => 'failed', 'error_type' => class_basename($e),
                'message' => 'Task stopped; inspect private first-contact ledger and systemd status.'], JSON_THROW_ON_ERROR));

            return self::FAILURE;
        }
    }

    private function runtimeConfiguration(): void
    {
        // The main web instance can have an older config cache. Dedicated service uses its own uncached config path.
        foreach (['first_contact', 'console', 'customer_contacts', 'gmail', 'gmail_spam', 'contact_investigation'] as $key) {
            if (config($key) === null) {
                config([$key => require config_path($key.'.php')]);
            }
        }
    }
}
