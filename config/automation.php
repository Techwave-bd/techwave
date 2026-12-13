<?php

return [
    'knowledge_dimensions' => (int) env('KNOWLEDGE_EMBEDDING_DIMENSIONS', 768),
    'knowledge_embedding_model' => env('KNOWLEDGE_EMBEDDING_MODEL', 'text-embedding-3-small'),
    'knowledge_openai_key' => env('OPENAI_API_KEY'),
    'knowledge_pdftotext' => env('KNOWLEDGE_PDFTOTEXT', 'pdftotext'),
    'api_token' => env('AUTOMATION_API_TOKEN'),
    'n8n_url' => env('AUTOMATION_N8N_URL'),
    'n8n_token' => env('AUTOMATION_N8N_TOKEN'),
    'client_n8n_url' => env('AUTOMATION_CLIENT_N8N_URL'),
    'client_n8n_token' => env('AUTOMATION_CLIENT_N8N_TOKEN'),
    'meta_app_secret' => env('AUTOMATION_META_APP_SECRET'),
    'meta_verify_token' => env('AUTOMATION_META_VERIFY_TOKEN'),
    'meta_version' => env('AUTOMATION_META_VERSION'),
];
