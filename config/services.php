<?php

return [

    'track17' => [
        'token' => env('TRACK17_TOKEN'),
        'timeout' => (int) env('TRACK17_TIMEOUT', 20),
    ],

    'gmail' => [
        'gws_binary' => env('GWS_BINARY', 'gws'),
    ],

    'helpdesk' => [
        'account_id' => env('HELPDESK_ACCOUNT_ID'),
        'personal_access_token' => env('HELPDESK_PERSONAL_ACCESS_TOKEN'),
        'base_url' => env('HELPDESK_API_URL', 'https://api.helpdesk.com'),
        'current_agent_id' => env('HELPDESK_CURRENT_AGENT_ID'),
    ],

    'chatbot' => [
        'account_id' => env('CHATBOT_ACCOUNT_ID'),
        'access_token' => env('CHATBOT_DEVELOPER_ACCESS_TOKEN'),
        'base_url' => env('CHATBOT_API_URL', 'https://api.chatbot.com'),
    ],

    'console_new' => [
        'base_url' => env('CONSOLE_NEW_API_URL'),
        'token' => env('CONSOLE_NEW_API_TOKEN'),
        'timeout' => (int) env('CONSOLE_NEW_API_TIMEOUT', 15),
        'ticket_actions_enabled' => (bool) env('CONSOLE_NEW_TICKET_ACTIONS_ENABLED', false),
    ],

    'draft_ai' => [
        'provider' => env('DRAFT_AI_PROVIDER', 'minimax'),
    ],

    'omniroute' => [
        'api_key' => env('OMNIROUTE_API_KEY'),
        'base_url' => env('OMNIROUTE_API_URL', 'http://127.0.0.1:20138/v1'),
        'model' => env('OMNIROUTE_MODEL', 'codex/gpt-6.1-sol'),
        'timeout' => (int) env('OMNIROUTE_TIMEOUT', 180),
        'max_completion_tokens' => (int) env('OMNIROUTE_MAX_COMPLETION_TOKENS', 12000),
    ],

    'minimax' => [
        'api_key' => env('MINIMAX_API_KEY'),
        'base_url' => env('MINIMAX_API_URL', 'https://api.minimax.io/v1'),
        'model' => env('MINIMAX_MODEL', 'MiniMax-M3'),
        'timeout' => (int) env('MINIMAX_TIMEOUT', 180),
        'max_completion_tokens' => (int) env('MINIMAX_MAX_COMPLETION_TOKENS', 12000),
        'research_synthesis_ticket_chunk_size' => (int) env('MINIMAX_RESEARCH_SYNTHESIS_TICKET_CHUNK_SIZE', 5),
    ],

    'n8n' => [
        'internal_api_token' => env('N8N_INTERNAL_API_TOKEN'),
        'work_internal_api_token' => env('N8N_WORK_INTERNAL_API_TOKEN'),
        'analysis_internal_api_token' => env('N8N_ANALYSIS_INTERNAL_API_TOKEN'),
        'base_url' => env('N8N_BASE_URL', 'http://127.0.0.1:5678'),
        'draft_webhook_path' => env('N8N_DRAFT_WEBHOOK_PATH', '/webhook/product-question-draft-v1'),
        'product_question_workflow_version' => env('N8N_PRODUCT_QUESTION_WORKFLOW_VERSION', '1.1.0'),
        'ticket_investigation_enabled' => env('N8N_TICKET_INVESTIGATION_ENABLED', false),
        'ticket_investigation_webhook_path' => env('N8N_TICKET_INVESTIGATION_WEBHOOK_PATH', '/webhook/ticket-draft-v2'),
        'ticket_draft_webhook_path' => env('N8N_TICKET_DRAFT_WEBHOOK_PATH', '/webhook/ticket-draft-v1'),
        'webhook_token' => env('N8N_WEBHOOK_TOKEN'),
        'trigger_timeout' => (int) env('N8N_TRIGGER_TIMEOUT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
