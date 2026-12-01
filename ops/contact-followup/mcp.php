<?php

// Private stdio MCP bridge. No HTTP listener, arbitrary URLs or business write tools.
use App\Services\CustomerContacts\Investigation\InvestigationTools;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// This private process receives its run directory explicitly, even when Laravel's
// existing production config cache predates this feature.
config(['contact_investigation' => require dirname(__DIR__, 2).'/config/contact_investigation.php']);
foreach (['first_contact', 'customer_contacts', 'gmail'] as $key) {
    if (config($key) === null) {
        config([$key => require dirname(__DIR__, 2).'/config/'.$key.'.php']);
    }
}
$runId = $argv[1] ?? '';
$phase = $argv[2] ?? '';
if (! preg_match('/\A[a-f0-9]{32}\z/', $runId) || ! in_array($phase, ['investigator', 'reviewer'], true)) {
    exit(2);
}
$tools = $app->make(InvestigationTools::class);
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
                'serverInfo' => ['name' => 'csi-contact-investigation', 'version' => '1.0.0']],
            'ping' => new stdClass,
            'tools/list' => ['tools' => $tools->definitions()],
            'tools/call' => ['content' => [['type' => 'text', 'text' => json_encode($tools->call($runId, $phase,
                $request['params']['name'] ?? '', (array) ($request['params']['arguments'] ?? [])), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]]],
            default => throw new RuntimeException('Unknown MCP method.'),
        };
        $response = ['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $result];
    } catch (Throwable) {
        $response = ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null,
            'error' => ['code' => -32602, 'message' => 'Investigation request rejected; no business action was executed.']];
    }
    fwrite(STDOUT, json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
    fflush(STDOUT);
}
