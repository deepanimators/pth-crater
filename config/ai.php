<?php

/*
| AI assistant module (Modules/AiAssistant). Everything is env driven and OFF by default:
| with no AI_PROVIDER nothing ever leaves the server. Provider keys live only in server env (ADR-012).
| Models are configuration, never hard-coded in features (ADR-005).
*/
return [
    // Global kill-switch: when true no company can use AI, whatever its own settings say.
    'kill_switch' => env('AI_KILL_SWITCH', false),

    // none (default, AI unavailable) | gateway (OpenAI-compatible HTTP, e.g. Vercel AI Gateway) | fake (tests / demos only)
    'provider' => env('AI_PROVIDER', 'none'),

    'gateway' => [
        // OpenAI-compatible base URL; the client calls {base_url}/chat/completions. Must be https.
        'base_url' => env('AI_GATEWAY_URL'),
        'api_key' => env('AI_GATEWAY_API_KEY'),
        'timeout' => (int) env('AI_GATEWAY_TIMEOUT', 60),
        // Optional JSON passed through as `providerOptions` (e.g. region / provider routing in the gateway). Owner decision.
        'provider_options' => env('AI_GATEWAY_PROVIDER_OPTIONS'),
    ],

    // Model per tier (ADR-006). The default feature uses `chat`.
    'models' => [
        'chat' => env('AI_MODEL_CHAT'),
    ],

    // none (default) | fake. A real OCR/vision provider is a separate integration (see docs).
    'ocr_provider' => env('AI_OCR_PROVIDER', 'none'),

    'limits' => [
        'max_message_chars' => 4000,
        'max_history_messages' => 10,
        'max_history_chars' => 20000,
        'max_tool_iterations' => 4,
        'max_tool_result_chars' => 8000,
        'max_data_block_chars' => 8000,
        'max_output_tokens' => 1024,
        'max_proposals_per_turn' => 3,
        'default_monthly_tokens' => 200000,
        'max_monthly_tokens' => 5000000,
        'warn_at' => 0.8,
        'ocr_tokens_per_page' => 1500,
        'proposal_ttl_hours' => 24,
    ],

    // Version of the plain-language notice the owner must accept before enabling AI for a company (ADR-009).
    'notice_version' => 'v1',

    // action => executor class (runs only after a human confirms a proposal)
    'executors' => [
        'create_bill_draft' => \Modules\AiAssistant\Services\Executors\CreateBillDraftExecutor::class,
    ],
];
