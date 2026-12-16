<?php

namespace App\Services;

use App\Support\ResponseText;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * 2-5「API 错误处理」的有界重试。
 *
 * 文章只给出 Http::...->retry(...)->post(...) 这一段（原文见 ch02-model-api/snippets/2-5.retry.snippet.php），
 * 没有给出类。本仓库把它包成一个服务，$key 和 $payload 的准备方式沿用 2-3 的 PostSummary，
 * 以便用 Http::fake() 测试重试条件。retry() 的三个参数与原文一致。
 */
final class RetryingPostSummary
{
    public function __construct(private readonly PostSummary $summary)
    {
    }

    public function summarize(string $post): string
    {
        $key = $this->summary->key();
        $payload = $this->summary->payload($post);

        $response = Http::withToken($key)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(90)
            ->retry(
                3, // 最多尝试 3 次，包括第一次
                fn (int $attempt) => random_int(0, 500 * 2 ** $attempt), // 指数退避 + 随机抖动（毫秒）
                function (\Throwable $e, PendingRequest $request): bool {
                    if (! $e instanceof RequestException) {
                        return false; // 连接失败或读取超时：不自动重试
                    }
                    $status = $e->response->status();
                    if ($status === 429) {
                        // 额度不足等待也没用，只重试短时限流
                        return $e->response->json('error.code') !== 'insufficient_quota';
                    }

                    return in_array($status, [500, 502, 503], true);
                },
            )
            ->post('https://api.openai.com/v1/responses', $payload);

        $data = $response->json();
        if (!is_array($data)) {
            throw new RuntimeException('上游响应不是 JSON 对象');
        }

        return ResponseText::extract($data);
    }
}
