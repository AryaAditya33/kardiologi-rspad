<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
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

    'gemini' => [
        'enabled' => filter_var(env('GEMINI_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'api_key' => env('GEMINI_API_KEY'),
        'api_keys' => array_values(array_unique(array_filter(array_map(
            'trim',
            array_merge(
                [(string) env('GEMINI_API_KEY', '')],
                explode(',', (string) env('GEMINI_API_KEYS', ''))
            )
        )))),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash'),
        'fallback_models' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'GEMINI_FALLBACK_MODELS',
                'gemini-3.6-flash,gemini-3-flash-preview,gemini-3.5-flash-lite,gemini-3.1-flash-lite,gemini-3.7-flash,gemini-3.8-flash,gemini-flash-lite-latest,gemma-4-31b-it'
            ))
        ))),
        'auto_discover' => filter_var(env('GEMINI_AUTO_DISCOVER', true), FILTER_VALIDATE_BOOLEAN),
        'timeout' => max(5, (int) env('GEMINI_TIMEOUT', 25)),
    ],

    'groq' => [
        'enabled' => filter_var(env('GROQ_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'base_url' => rtrim((string) env('GROQ_BASE_URL', 'https://api.groq.com/openai/v1'), '/'),
        'api_key' => env('GROQ_API_KEY'),
        'models' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'GROQ_VISION_MODELS',
                'meta-llama/llama-4-scout-17b-16e-instruct,meta-llama/llama-4-maverick-17b-128e-instruct'
            ))
        ))),
        'timeout' => max(5, (int) env('GROQ_TIMEOUT', 25)),
    ],

    'openrouter' => [
        'enabled' => filter_var(env('OPENROUTER_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'base_url' => rtrim((string) env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'), '/'),
        'api_key' => env('OPENROUTER_API_KEY'),
        'models' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'OPENROUTER_VISION_MODELS',
                'qwen/qwen2.5-vl-72b-instruct:free,google/gemma-3-27b-it:free,meta-llama/llama-4-scout:free'
            ))
        ))),
        'timeout' => max(5, (int) env('OPENROUTER_TIMEOUT', 30)),
    ],

    'ai_fallback' => [
        'base_url' => rtrim((string) env('AI_FALLBACK_BASE_URL', ''), '/'),
        'api_key' => env('AI_FALLBACK_API_KEY'),
        'model' => env('AI_FALLBACK_MODEL'),
        'timeout' => max(5, (int) env('AI_FALLBACK_TIMEOUT', 30)),
    ],

    'local_ocr' => [
        'enabled' => filter_var(env('LOCAL_OCR_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'python_bin' => (string) env('LOCAL_OCR_PYTHON_BIN', ''),
        'script' => (string) env('LOCAL_OCR_SCRIPT', base_path('python/holter_ocr/holter_ocr.py')),
        'http_url' => rtrim((string) env('LOCAL_OCR_HTTP_URL', ''), '/'),
        'timeout' => max(10, (int) env('LOCAL_OCR_TIMEOUT', 90)),
    ],

];
