<?php

use App\Models\CommerceProduct;
use App\Models\CommerceSite;
use App\Models\ProductQuestion;
use App\Services\ProductQuestions\N8nProductQuestionDraftService;
use App\Services\ProductQuestions\ProductQuestionDraftReplayRunner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$ready = Http::connectTimeout(2)->timeout(3)->get(rtrim((string) config('services.n8n.base_url'), '/').'/healthz/readiness');
if (! $ready->successful()) {
    throw new RuntimeException('n8n is not ready; no replay requests created.');
}
$worker = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
if ($worker === false || $worker < 0 || $worker > 3) {
    throw new RuntimeException('Supply worker 0..3.');
}
$runKey = $argv[2] ?? 'request-routing-replay-20261030-v131-ready';
if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $runKey)) {
    throw new RuntimeException('Invalid run key.');
}
$dir = storage_path('app/private/'.$runKey);
if (! is_dir($dir)) {
    mkdir($dir, 0700, true);
}
$cases = [
    ['site' => 'dorriswedding', 'external_id' => 5201],
    ['site' => 'dorriswedding', 'external_id' => 4999],
    ['site' => 'dorriswedding', 'external_id' => 5176],
    ['site' => 'dressafford', 'external_id' => 916],
    ['site' => 'dorriswedding', 'external_id' => 5660],
    ['site' => 'dorriswedding', 'external_id' => 5384],
];
foreach ($cases as $index => $case) {
    if ($index % 4 !== $worker) {
        continue;
    }
    $path = $dir.'/'.$case['site'].'-'.$case['external_id'].'.json';
    if (is_file($path)) {
        continue;
    }
    $site = CommerceSite::where('site_key', $case['site'])->firstOrFail();
    $question = ProductQuestion::where('commerce_site_id', $site->id)->where('external_id', $case['external_id'])->firstOrFail();
    $product = CommerceProduct::where('commerce_site_id', $site->id)->where('sn', $question->sn)->firstOrFail();
    $result = ['source_site' => $case['site'], 'external_id' => $question->external_id, 'sn' => $question->sn, 'question' => $question->question, 'product_synced_at' => $product->synced_at, 'started_at' => now()->toIso8601String()];
    try {
        $result['predictions'] = app(ProductQuestionDraftReplayRunner::class)->run(
            site: $site, product: $product,
            cases: [['id' => 'requests-'.$case['site'].'-'.$case['external_id'], 'question' => $question->question]],
            workflowKey: N8nProductQuestionDraftService::WORKFLOW_KEY, workflowVersion: '1.3.1',
            batchSize: 1, timeoutSeconds: 1500, pollMilliseconds: 2000,
            progress: fn (string $message) => print ($message.PHP_EOL),
        );
    } catch (Throwable $exception) {
        $result['failure'] = ['type' => $exception::class, 'message' => $exception->getMessage()];
    }
    $result['finished_at'] = now()->toIso8601String();
    file_put_contents($path, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}
