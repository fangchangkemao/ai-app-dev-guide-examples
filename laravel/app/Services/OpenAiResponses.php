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

    public function create(array $payload): array
    {
        $key = config('services.openai.key');
        if (!is_string($key) || $key === '') {
            throw new RuntimeException('请配置 OPENAI_API_KEY');
        }

        $response = Http::withToken($key)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(90)
            ->post('https://api.openai.com/v1/responses', $payload);

        $response->throw();
        $data = $response->json();
        if (!is_array($data)) {
            throw new RuntimeException('上游响应不是 JSON 对象');
        }

        return $data;
    }
}
