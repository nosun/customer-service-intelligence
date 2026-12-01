<?php

return [
    'engine' => env('PRODUCT_QUESTION_DRAFT_ENGINE', 'n8n'),
    'mode' => 'trial', // Trial never previews, publishes, closes or notifies customers.
    'sites' => ['dressafford', 'ellenbridals'],
    'new_questions_since' => '2026-10-27T11:16:56Z',
    'directory' => env('QA_CODEX_DIRECTORY', storage_path('app/private/qa-codex')),
    'codex_binary' => env('QA_CODEX_BINARY', '/opt/customer-service-intelligence-ops/qa-automation/codex/bin/codex'),
    'codex_home' => env('QA_CODEX_HOME', '/var/lib/csi-qa-codex'),
    'runtime_manifest' => storage_path('app/qa-automation/codex-runtime.json'),
    'model' => env('QA_CODEX_MODEL'),
    'inherit_codex_runtime' => true,
    'timeout' => 480,
    'max_tool_calls' => 24,
    'max_output_bytes' => 12000000,
    'max_attempts' => 2,
];
