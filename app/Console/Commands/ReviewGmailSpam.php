<?php

namespace App\Console\Commands;

use App\Services\Gmail\GwsClient;
use App\Services\Gmail\SpamReviewNotifier;
use App\Services\Gmail\SpamReviewService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ReviewGmailSpam extends Command
{
    protected $signature = 'gmail:spam-review
        {--account= : dressafford or ellenbridals; defaults to both}
        {--days= : Only inspect mail received within N days; default inventories all current spam}
        {--page-limit=100 : Maximum pages per mailbox; truncation is an error}
        {--restore : Restore high confidence customer messages; requires modify OAuth scope}
        {--scheduled : Use configured enable/restore switches for the systemd timer}
        {--forward-only : Forward already restored customer mail without rescanning spam}
        {--notify-only : Retry pending Feishu reports without reading mail or calling MiniMax}';

    protected $description = 'Review Gmail spam using MiniMax, optionally restore customer mail and notify Feishu';

    public function handle(SpamReviewService $reviewer, SpamReviewNotifier $notifier): int
    {
        if ($this->option('scheduled') && ! config('gmail_spam.enabled')) {
            $this->info('Scheduled Gmail spam review is disabled.');

            return self::SUCCESS;
        }
        if ($this->option('forward-only') && (! config('gmail_spam.forward_enabled') || $this->option('notify-only'))) {
            $this->error('--forward-only requires forwarding enabled and cannot be combined with --notify-only.');

            return self::INVALID;
        }
        $days = $this->option('days');
        if (($days !== null && (! ctype_digit((string) $days) || (int) $days < 1))
            || ! ctype_digit((string) $this->option('page-limit')) || (int) $this->option('page-limit') < 1) {
            $this->error('--days and --page-limit must be positive integers.');

            return self::INVALID;
        }
        $accounts = config('gmail_spam.accounts', []);
        if ($accounts === []) {
            $this->error('No Gmail spam accounts configured; refresh the application config cache.');

            return self::FAILURE;
        }
        if ($this->option('account')) {
            if (! isset($accounts[$this->option('account')])) {
                $this->error('Unknown account.');

                return self::INVALID;
            }
            $accounts = [$this->option('account') => $accounts[$this->option('account')]];
        }
        $lock = Cache::lock('gmail-spam-review', 21600);
        if (! $lock->get()) {
            $this->error('Another Gmail spam review is running.');

            return self::FAILURE;
        }
        $failed = false;
        try {
            if (! $this->option('notify-only')) {
                foreach ($accounts as $account => $settings) {
                    $this->info($account.' '.$settings['email']);
                    $run = $reviewer->scan($settings['email'], new GwsClient($settings['config_dir']),
                        $days === null ? null : (int) $days,
                        (bool) $this->option('restore') || ($this->option('scheduled') && config('gmail_spam.restore_enabled')),
                        (int) $this->option('page-limit'), fn ($message) => $this->line($message),
                        (bool) $this->option('forward-only'));
                    $this->line(json_encode(['run_id' => $run->id, 'status' => $run->status,
                        'error' => $run->error, 'report' => $run->report], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                    $failed = $failed || $run->status !== 'completed';
                }
            }
            try {
                $this->line('Feishu: '.json_encode($notifier->sendPending()));
            } catch (\Throwable $exception) {
                $this->error($exception->getMessage());
                $failed = true;
            }
        } finally {
            $lock->release();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
