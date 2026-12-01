<?php

use App\Services\ProductQuestions\Codex\Tools;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['qa_codex' => require dirname(__DIR__, 2).'/config/qa_codex.php']);
$id = $argv[1] ?? '';
$phase = $argv[2] ?? '';
if (! preg_match('/\A[a-f0-9]{32}\z/', $id) || $phase !== 'investigator') {
    exit(2);
}
$tools = $app->make(Tools::class);
while (($line = fgets(STDIN, 1000002)) !== false) {
    if (strlen($line) > 1000000 || ! str_ends_with($line, "\n")) {
        exit(2);
    }
    try {
        $request = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
        if (! array_key_exists('id', $request)) {
            continue;
        }
        $result = match ($request['method'] ?? '') {
            'initialize' => ['protocolVersion' => '2024-11-05', 'capabilities' => ['tools' => new stdClass],
                'serverInfo' => ['name' => 'csi-qa-investigation', 'version' => '2.0.0']],
            'ping' => new stdClass,
            'tools/list' => ['tools' => $tools->definitions()],
            'tools/call' => $tools->call($id, $phase, $request['params']['name'] ?? '', (array) ($request['params']['arguments'] ?? [])),
            default => throw new RuntimeException('Unknown method.'),
        };
        $response = ['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $result];
    } catch (Throwable) {
        $response = ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null,
            'error' => ['code' => -32602, 'message' => 'QA evidence request rejected. No business write was executed.']];
    }
    fwrite(STDOUT, json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
    fflush(STDOUT);
}
