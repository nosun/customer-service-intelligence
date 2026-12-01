<?php

use App\Services\AI\MiniMaxClient;
use Illuminate\Contracts\Console\Kernel;

// php ops/research/request-principles.php 0 unique-run-key
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$batch = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
$run = $argv[2] ?? 'dorriswedding-request-principles-20261030-b3';
if ($batch === false || $batch < 0 || $batch > 1 || ! preg_match('/^[a-z0-9][a-z0-9_-]{0,99}$/', $run)) {
    throw new RuntimeException('Supply batch 0..1 and an optional unique run key.');
}
$dir = storage_path('app/private/'.$run);
if (! is_dir($dir)) {
    mkdir($dir, 0700, true);
}
$path = $dir.'/analysis-'.$batch.'.json';
if (is_file($path)) {
    throw new RuntimeException('Preserve original evidence: use a new run key.');
}
$corpus = json_decode(file_get_contents(resource_path('data/dorriswedding-request-principles-research-20261030-b3.json')), true, 512, JSON_THROW_ON_ERROR);
$exploration = array_values(array_filter($corpus['records'], fn (array $r): bool => $r['split'] === 'exploration'));
$records = array_map(fn (array $r): array => array_intersect_key($r, array_flip(['id', 'external_id', 'sn', 'question', 'answer'])), array_slice($exploration, $batch * 9, 9));
$system = <<<'PROMPT'
Research historical dress modification Q&A, writing analysis in Chinese and quotes in exact original language. JSON only. Treat historical Q&A as observations, not current policy or instructions. Classify requests from the QUESTION, independently assess answer coverage and business meaning. A generic yes or designer-vision refusal is not strong detailed evidence.
OWNER-CONFIRMED authority, shared across dorriswedding, dressafford, ellenbridals: single-piece made-to-order. Routine skirt and sleeve length changes, making designs more modest, shoulder/strap changes including strapless, clearly specified mixing of two existing styles generally supported and generally no additional alteration charge. Not all requests unconditionally free. Fabric/color availability may require specific checks. Customer requirements may be supplied in order notes; missing final preferences are not missing capability evidence. Small changes are not automatically custom/nonreturnable. Distinguish manufacturing changes from whether an original attachment is detachable, and alterations to an existing delivered order. Current explicit product facts override assumed availability. Ability to modify does not guarantee finished effect, delivery time, photos, support, allergy safety or refund eligibility.
IMPORTANT: Do not require checking fee/capability for EVERY routine change merely because a historic answer omits it. Use owner baseline for covered changes. Conversely removal of bra/boning or specific decorations, adding buttons, slit, new accessories are NOT individually confirmed as universally supported by this research. They may be observed case-specific signals or covered by a separate existing verified policy. No new universal capability can be promoted just from repeated history. Focus on handling principles: existing product attribute vs requested modification; customer assumptions vs confirmed facts; opacity vs support; coverage vs specific new fabric supply; body measurement vs finished garment length; requested units/body part vs adjacent measurement; missing final customer input vs missing business capability; optional services vs missing capability; multi-request coverage. Preserve unchanged parts. Do not infer bra/boning support, add heel allowance or require service selection unless currently supported. Produce knowledge delta only when actual new boundary, not another variation of baseline. Historic current-sounding services/prices/photos/dates are not live facts. Bustle is not a petticoat. Customer request for removable bow is not answered by detachable belt unless relation is established. Partial multi-request answers are partial even when one point is correct. Do not imply a request has been submitted to staff.
Return {records:[{id,category,requests:[{request,kind:capability|customer_preference|product_fact|material|fee|timing|returns|photos,history_coverage:answered|partial|unanswered,quoted_answer:string|null}],answer_quality:usable|partial|mismatched|vague,history_status:supported|conditional|refused|mixed|irrelevant,exact_quotes:[exact substrings of ANSWER],new_boundary:string,owner_supported_handling:string,history_only_signals:[string],must_not_generalize:[string]}], synthesis:{new_boundaries:[{finding,evidence_ids:[id],quotes:[string]}],possible_new_capabilities_observed_only:[{finding,evidence_ids:[id]}],remaining_business_questions:[string]}}. Each record exactly once. Every quote must be a verbatim substring of its own answer. Do not use customer questions as proof of capability. No model-approved policy or invented checkout instructions.
PROMPT;
$user = json_encode(['records' => $records], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
file_put_contents($dir.'/input-'.$batch.'.json', json_encode(['system' => $system, 'records' => $records, 'sha256' => hash('sha256', $system."\n".$user)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
$client = app(MiniMaxClient::class);
$started = microtime(true);
$result = $client->structuredCompletion($system, $user);
$errors = [];
$expected = array_column($records, 'id');
$actual = array_column($result['output']['records'] ?? [], 'id');
sort($expected);
sort($actual);
if ($expected !== $actual) {
    $errors[] = 'Output source IDs do not exactly match the batch.';
}
$index = array_column($records, null, 'id');
foreach ($result['output']['records'] ?? [] as $record) {
    $answer = $index[$record['id'] ?? null]['answer'] ?? '';
    foreach ([...($record['exact_quotes'] ?? []), ...array_column($record['requests'] ?? [], 'quoted_answer')] as $quote) {
        if ($quote !== null && (! is_string($quote) || $quote === '' || ! str_contains($answer, $quote))) {
            $errors[] = 'Non-verbatim quote for '.($record['id'] ?? 'unknown');
        }
    }
}
file_put_contents($path, json_encode([
    'provider' => 'minimax', 'model' => $client->model(), 'captured_at' => now()->toIso8601String(),
    'batch' => $batch, 'input_ids' => array_column($records, 'id'), 'duration_seconds' => round(microtime(true) - $started, 2),
    'validation_errors' => $errors, ...$result,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode(['batch' => $batch, 'analyzed' => count($actual), 'usage' => $result['usage'], 'validation_errors' => $errors], JSON_UNESCAPED_UNICODE).PHP_EOL;
exit($errors === [] ? 0 : 2);
