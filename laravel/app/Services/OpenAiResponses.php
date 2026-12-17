<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * 第 4 章起各示例共用的 Responses API 调用层。
 *
 * 超时、认证、throw() 的写法与 2-3 的 PostSummary 相同；2-3 的类保持文章原样，不改用这里。
 */
final class OpenAiResponses
{
    public function model(): string
    {
        $model = config('services.openai.model');
        if (!is_string($model) || $model === '') {
            throw new RuntimeException('请配置 OPENAI_MODEL');
        }

        return $model;
    }

    /** $timeout：单次请求的读取超时（秒）。第 9 章的调用层按任务和剩余时间传入，其余调用方用默认值。 */
    public function create(array $payload, int $timeout = 90): array
    {
        $key = config('services.openai.key');
        if (!is_string($key) || $key === '') {
            throw new RuntimeException('请配置 OPENAI_API_KEY');
        }

        $response = Http::withToken($key)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout($timeout)
            ->post('https://api.openai.com/v1/responses', $payload);

        $response->throw();
        $data = $response->json();
        if (!is_array($data)) {
            throw new RuntimeException('上游响应不是 JSON 对象');
        }

        return $data;
    }
}
