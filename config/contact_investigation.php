<?php

return [
    'directory' => env('CONTACT_INVESTIGATION_DIRECTORY', storage_path('app/private/contact-investigations')),
    'codex_binary' => env('CONTACT_INVESTIGATION_CODEX_BINARY', 'codex'),
    'model' => env('CONTACT_INVESTIGATION_CODEX_MODEL'),
    'inherit_codex_runtime' => (bool) env('CONTACT_INVESTIGATION_INHERIT_CODEX_RUNTIME', true),
    'timeout' => (int) env('CONTACT_INVESTIGATION_TIMEOUT', 600),
    'max_tool_calls' => 30,
    'max_output_bytes' => 12000000,
    'live_enabled' => (bool) env('CONTACT_INVESTIGATION_LIVE_ENABLED', false),
];
