<?php

return [
    'enabled' => (bool) env('FIRST_CONTACT_AUTOMATION_ENABLED', false),
    'directory' => storage_path('app/private/first-contact-automation'),
    'authorization_id' => 'seawave-first-contact-2026-11-14',
    'template_version' => 'first-contact.agent.2026-11-15.v2',
    'page_limit' => 100,
    // Only the observed receipt format and verified merchant recipient are supported.
    'paypal_receipt_recipients' => ['dressafford' => ['dressafford+pay@gmail.com']],
    'feishu_webhook_url' => env('FEISHU_CONTACT_WEBHOOK_URL'),
    'feishu_signing_secret' => env('FEISHU_CONTACT_SIGNING_SECRET'),
];
