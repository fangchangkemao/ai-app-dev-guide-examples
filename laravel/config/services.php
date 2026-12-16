<?php

return [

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

    // 2-3「第一个 AI API 应用」：原文片段见 ch02-model-api/snippets/2-3.config-services.snippet.php
    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL'),
        // 第 6 章 RAG：向量化用的模型，与上面的文本模型分开配置
        'embedding_model' => env('OPENAI_EMBEDDING_MODEL'),
    ],

    // 3-5「Prompt 模板化」：列表摘要展示长度上限，fitsCard() 与 buildSummaryPrompt() 共用
    'summary' => ['max_chars' => 60],

    // 第 7 章 AI Agent：一次运行最多请求几次模型、最多花多少钱。
    // 单价（每百万 Token，美元）按所用模型的官方报价填写；仓库不内置任何模型的价格。
    'agent' => [
        'max_steps' => (int) env('AGENT_MAX_STEPS', 6),
        'max_cost_usd' => (float) env('AGENT_MAX_COST_USD', 0.05),
        'price_per_million' => [
            'input' => env('AGENT_PRICE_INPUT'),
            'cached_input' => env('AGENT_PRICE_CACHED_INPUT'),
            'output' => env('AGENT_PRICE_OUTPUT'),
        ],
    ],

    // 第 6 章 RAG：检索条数、最低相似度、一次回答的上下文预算（Token）。
    // 预算按所选模型和任务定，这里的数只是示例应用的取值，不是任何模型的上限。
    'rag' => ['top_k' => 4, 'min_score' => 0.2, 'context_tokens' => 6000],

];
