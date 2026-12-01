<?php

namespace App\Console\Commands;

use App\Services\CustomerContacts\Comments\CommentAutomation;
use App\Services\CustomerContacts\Comments\CommentClassifier;
use App\Services\CustomerContacts\Comments\CommentStore;
use Illuminate\Console\Command;

class RunOrderComments extends Command
{
    protected $signature = 'contacts:comments-run {--execute} {--initialize : Freeze current contacts as human-owned baseline} {--status} {--replay : Run synthetic model classification checks without business APIs}';

    protected $description = 'Seawave initial order comments: classify/review, limited authorized processing, or read-only status';

    public function handle(): int
    {
        foreach (['order_comments', 'first_contact', 'contact_investigation', 'customer_contacts', 'console', 'gmail', 'gmail_spam'] as $key) {
            if (config($key) === null) {
                config([$key => require config_path($key.'.php')]);
            }
        }
        try {
            if ($this->option('replay')) {
                $result = $this->replay();
            } elseif ($this->option('status')) {
                $result = app(CommentStore::class)->read('last-run') ?? app(CommentStore::class)->read('last-read-only') ?? ['state' => 'never_run'];
            } else {
                $result = app(CommentAutomation::class)->run((bool) $this->option('execute'), (bool) $this->option('initialize'));
            }
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return ($result['errors'] ?? 0) > 0 || ($result['notifications']['pending'] ?? 0) > 0 ? self::FAILURE : self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error(json_encode(['state' => 'failed', 'error_type' => class_basename($e),
                'message' => 'Inspect private order-comment audit; no automatic retry of unknown writes.']));

            return self::FAILURE;
        }
    }

    private function replay(): array
    {
        $store = app(CommentStore::class);
        $lock = $store->lock();
        $cases = [
            ['Thank you!', 'Candy Pink', 'no_request'],
            ['Hope it will fit me', 'White', 'no_request'],
            ['Heel height: 3.5"', 'Ivory', 'simple_measurements'],
            ["Heel height: 3.5\"\r\nArm Girth: 10\"", 'Ivory', 'simple_measurements'],
            ['Heel height: 3.5', 'Ivory', 'manual'],
            ['Please make sure this dress is in IVORY', 'Ivory', 'same_color'],
            ['Please make sure this dress is in IVORY', 'White', 'manual'],
            ['Please make it shorter, I am 5 feet 3. Thank you!', 'Ivory', 'manual'],
            ['For a 13 teenager girl, height 1.62 cm', 'White', 'manual'],
        ];
        $report = ['mode' => 'synthetic_model_replay', 'cases' => [], 'errors' => 0];
        try {
            foreach ($cases as $n => [$text, $color, $expected]) {
                $input = ['policy_version' => config('order_comments.policy_version'), 'order' => 'dad20990101-'.($n + 1),
                    'contacts' => [['id' => $n + 1, 'source_comment' => $text, 'item_ids' => [101]]],
                    'items' => [['id' => 101, 'type' => 'dress', 'status' => 1, 'item_code' => 'FIXTURE', 'color' => $color,
                        'size' => '8', 'quantity' => 1, 'custom_measurements' => [], 'additional_service' => [], 'item_note' => $text]]];
                $r = app(CommentClassifier::class)->classify($input);
                $actual = $r['plan']['decisions'][0]['category'];
                $report['cases'][] = ['case' => $n + 1, 'expected' => $expected, 'actual' => $actual, 'run_id' => $r['run_id'], 'passed' => $actual === $expected];
                if ($actual !== $expected) {
                    $report['errors']++;
                }
                $store->write('last-replay', $report);
                $this->line('Synthetic case '.($n + 1).': '.$actual);
            }

            return $report;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
