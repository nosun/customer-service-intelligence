<?php

return [
    'enabled' => env('GMAIL_SPAM_REVIEW_ENABLED', false),
    'restore_enabled' => env('GMAIL_SPAM_RESTORE_ENABLED', false),
    'forward_enabled' => env('GMAIL_SPAM_FORWARD_ENABLED', false),
    'forward_to' => env('GMAIL_SPAM_FORWARD_TO', '1819225927@tickets.helpdesk.com'),
    'accounts' => (require __DIR__.'/gmail.php')['accounts'],
    'feishu_webhook_url' => env('FEISHU_SPAM_WEBHOOK_URL'),
    'feishu_signing_secret' => env('FEISHU_SPAM_SIGNING_SECRET'),
];
