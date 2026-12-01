<?php

use App\Models\CommerceProduct;
use App\Models\CommerceSite;
use App\Services\ProductQuestions\N8nProductQuestionDraftService;
use App\Services\ProductQuestions\ProductQuestionDraftReplayRunner;
use App\Services\TradeManager\ProductCatalogSyncService;
use Illuminate\Contracts\Console\Kernel;

// php ops/research/request-principles-holdout.php worker-index worker-count
// Runs existing n8n on hidden replay copies, never submits customer answers.
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$worker = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
$workers = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT);
if ($worker === false || $workers === false || $workers < 1 || $workers > 4 || $worker < 0 || $worker >= $workers) {
    throw new RuntimeException('Supply worker index 0..N-1 and worker count 1..4.');
}
$corpus = json_decode(file_get_contents(resource_path('data/dorriswedding-request-principles-research-20261030-b3.json')), true, 512, JSON_THROW_ON_ERROR);
$records = array_values(array_filter($corpus['records'], fn (array $row): bool => $row['split'] === 'holdout'));
$site = CommerceSite::where('site_key', 'dorriswedding')->firstOrFail();
$dir = storage_path('app/private/dorriswedding-request-principles-20261030-b3');
if (! is_dir($dir)) {
    mkdir($dir, 0700, true);
}
foreach ($records as $i => $record) {
    if ($i % $workers !== $worker) {
        continue;
    }
    $path = $dir.'/replay-'.$record['external_id'].'.json';
    if (is_file($path)) {
        echo 'already-recorded='.$record['external_id'].PHP_EOL;

        continue;
    }
    $result = [
        'source_site' => 'dorriswedding', 'source_id' => $record['id'], 'external_id' => $record['external_id'],
        'sn' => $record['sn'], 'question' => $record['question'], 'frozen_expectations' => $record['frozen_expectations'],
        'started_at' => now()->toIso8601String(), 'reply_style_version' => N8nProductQuestionDraftService::REPLY_STYLE_VERSION,
        'workflow_key' => N8nProductQuestionDraftService::WORKFLOW_KEY, 'workflow_version' => N8nProductQuestionDraftService::WORKFLOW_VERSION,
    ];
    try {
        $sync = app(ProductCatalogSyncService::class)->sync($site, $record['sn']);
        $result['product_sync'] = $sync;
        if (($sync['status'] ?? null) !== 'completed') {
            throw new RuntimeException('Current product refresh failed; no substitute product used.');
        }
        $product = CommerceProduct::where('commerce_site_id', $site->id)->where('sn', $record['sn'])->where('sync_status', 'completed')->firstOrFail();
        // Never pass the historical answer, expectations or model research into drafting.
        $result['predictions'] = app(ProductQuestionDraftReplayRunner::class)->run(
            site: $site, product: $product,
            cases: [['id' => 'b3-dw-'.$record['external_id'], 'question' => $record['question']]],
            workflowKey: N8nProductQuestionDraftService::WORKFLOW_KEY,
            workflowVersion: N8nProductQuestionDraftService::WORKFLOW_VERSION,
            batchSize: 1, timeoutSeconds: 600, pollMilliseconds: 2000,
            progress: fn (string $message) => print ($message.PHP_EOL),
        );
    } catch (Throwable $exception) {
        $result['failure'] = ['type' => $exception::class, 'message' => $exception->getMessage()];
    }
    $result['finished_at'] = now()->toIso8601String();
    file_put_contents($path, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    echo 'recorded='.$record['external_id'].PHP_EOL;
}
