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
        // 7-4：计划最多几步。7-5：放回上下文的长期记忆预算；较早的工具结果保留几条原样、其余截到多少字
        'max_plan_steps' => 5,
        'memory_tokens' => 300,
        'keep_tool_outputs' => 2,
        'tool_output_chars' => 2000,
        // 7-7：一次多智能体协作里，协调者和专员加起来最多请求几次模型
        'team_max_model_calls' => 8,
        'price_per_million' => [
            'input' => env('AGENT_PRICE_INPUT'),
            'cached_input' => env('AGENT_PRICE_CACHED_INPUT'),
            'output' => env('AGENT_PRICE_OUTPUT'),
        ],
    ],

    // 第 9 章 AI 应用工程化：统一调用层（App\Ai\ModelGateway）的参数
    'ai' => [
        // 9-3：一个模型上最多发几次请求，包括第一次
        'max_attempts' => 3,
        // 9-4：结果缓存保留多久（秒）
        'cache_seconds' => 86400,
        // 9-10：每个用户每天、每个任务最多请求几次模型；'*' 是没单独列出的任务的上限
        'daily_calls' => ['*' => (int) env('AI_DAILY_CALLS', 50)],
        // 9-10：每个用户每天的估算费用上限（美元）；留空不限
        'daily_cost_usd' => env('AI_DAILY_COST_USD'),
        // 9-2：每个用户同时在排队或执行的摘要任务上限；超过多少分钟没结束的任务不再占名额
        'max_active_tasks' => 2,
        'task_stale_minutes' => 15,
        // 9-8：可以查看别人审计记录的用户 ID
        'auditor_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('AI_AUDITOR_USER_IDS', ''))))),
        // 9-9：备用模型标识；留空就没有备用模型
        'fallback_model' => env('OPENAI_FALLBACK_MODEL'),
        // 9-5：估算费用用的单价（每百万 Token，美元），与第 7 章读同一组环境变量。
        // 备用模型的价格与主模型不同时，这里的估算对备用模型那几次不准。
        'price_per_million' => [
            'input' => env('AGENT_PRICE_INPUT'),
            'cached_input' => env('AGENT_PRICE_CACHED_INPUT'),
            'output' => env('AGENT_PRICE_OUTPUT'),
        ],
    ],

    // 10-2 Streaming Chat：一次请求的上下文预算和留给回答的 Token 数。示例取值，不是任何模型的上限
    'chat' => ['context_tokens' => 4000, 'output_tokens' => 1024],

    // 第 6 章 RAG：检索条数、最低相似度、一次回答的上下文预算（Token）。
    // 预算按所选模型和任务定，这里的数只是示例应用的取值，不是任何模型的上限。
    'rag' => [
        'top_k' => 4,
        'min_score' => 0.2,
        'context_tokens' => 6000,
        // 6-6：vector 只用向量；hybrid 向量 + 关键词。6-7：rerank 打开后先取 rerank_pool 条再重排序
        'retriever' => env('RAG_RETRIEVER', 'vector'),
        'rerank' => (bool) env('RAG_RERANK', false),
        'rerank_pool' => 12,
    ],

];
