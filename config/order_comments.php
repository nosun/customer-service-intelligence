<?php

return [
    'enabled' => (bool) env('ORDER_COMMENT_AUTOMATION_ENABLED', false),
    'directory' => storage_path('app/private/order-comment-automation'),
    'authorization_id' => 'seawave-order-comments-2026-11-26',
    'policy_version' => 'order-comments.v2',
    'limit' => 3,
    'page_limit' => 100,
    'codex_binary' => '/opt/customer-service-intelligence-ops/qa-automation/codex/bin/codex',
    'codex_home' => '/var/lib/csi-qa-codex',
    'timeout' => 300,
];
