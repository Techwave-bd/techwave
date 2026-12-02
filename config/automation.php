<?php

return [
    'knowledge_dimensions' => (int) env('KNOWLEDGE_EMBEDDING_DIMENSIONS', 768),
    'api_token' => env('AUTOMATION_API_TOKEN'),
    'n8n_url' => env('AUTOMATION_N8N_URL'),
    'n8n_token' => env('AUTOMATION_N8N_TOKEN'),
    'meta_app_secret' => env('AUTOMATION_META_APP_SECRET'),
    'meta_verify_token' => env('AUTOMATION_META_VERIFY_TOKEN'),
    'meta_version' => env('AUTOMATION_META_VERSION'),
];
