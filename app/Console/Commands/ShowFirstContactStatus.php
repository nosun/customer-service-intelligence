<?php

namespace App\Console\Commands;

use App\Services\CustomerContacts\FirstContactStore;
use Illuminate\Console\Command;

class ShowFirstContactStatus extends Command
{
    protected $signature = 'contacts:first-round-status {--order= : Include this order\'s frozen first email and review references}';

    protected $description = 'Read hourly first-contact results and pending human reviews without business writes';

    public function handle(): int
    {
        if (config('first_contact') === null) {
            config(['first_contact' => require config_path('first_contact.php')]);
        }
        $store = app(FirstContactStore::class);
        $data = ['latest_run' => $store->read('latest-run'), 'orders' => []];
        foreach ($store->orders() as $record) {
            if ($this->option('order') && $this->option('order') !== $record['order_number']) {
                continue;
            }
            $summary = array_intersect_key($record, array_flip(['order_number', 'state', 'waiting_state', 'review_due_at', 'last_checked_at', 'attention', 'review']));
            $summary['receipt'] = $record['receipt'] ?? null;
            $summary['note_states'] = array_map(fn ($note) => $note['state'], $record['notes'] ?? []);
            if ($this->option('order')) {
                $summary['subject'] = $record['mail']['subject'];
                $summary['body'] = $record['mail']['body'];
            }
            $data['orders'][] = $summary;
        }
        $data['alerts'] = [];
        foreach (glob($store->directory().'/alert-*.json') ?: [] as $path) {
            $alert = $store->read(basename($path, '.json'));
            if (! $this->option('order') || $alert['order'] === $this->option('order')) {
                $data['alerts'][] = $alert;
            }
        }
        $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
