<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 9-5 Observability：调用层每处理一次任务写一行。没有存放输入或输出原文的列。 */
class AiCall extends Model
{
    public const OK = 'ok';             // 模型给出了结果

    public const CACHE = 'cache';       // 缓存命中，没有请求模型

    public const FAILED = 'failed';     // 请求了模型，没有拿到可用结果

    public const BLOCKED = 'blocked';   // 模型给出了结果，输出检查没通过（9-7）

    public const OVER_QUOTA = 'over_quota'; // 超出每日额度，没有请求模型（9-10）

    protected $fillable = ['user_id', 'task', 'status', 'degraded', 'model', 'prompt_version', 'input_hash', 'attempts',
        'input_tokens', 'cached_input_tokens', 'output_tokens', 'cost_usd', 'elapsed_ms', 'passed_check', 'response_id', 'error_type'];

    protected function casts(): array
    {
        return ['degraded' => 'boolean', 'passed_check' => 'boolean', 'cost_usd' => 'float', 'attempts' => 'integer',
            'input_tokens' => 'integer', 'cached_input_tokens' => 'integer', 'output_tokens' => 'integer', 'elapsed_ms' => 'integer'];
    }
}
