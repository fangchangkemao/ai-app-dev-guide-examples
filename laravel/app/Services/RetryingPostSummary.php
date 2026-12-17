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
 * 返回值的形状也与 PostSummary::summarize() 相同，PostSummaryController 注入的就是这个类。
 * 重试条件在第 9 章之后按 OpenAI 错误码页（https://developers.openai.com/api/docs/guides/error-codes，2026-12-17 查阅）
 * 改过两处：不再重试 502（页面的错误表里没有 502）；不重试的 429 改为看 error.type 的 insufficient_quota
 * 和页面列出的余额、花费上限、用量上限几个 error.code。次数和退避的写法没有改。elapsed_ms 包含重试之间的等待。
 */
final class RetryingPostSummary
{
    public function __construct(private readonly PostSummary $summary)
    {
    }

    public function summarize(string $post): array
    {
        $started = microtime(true);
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
                        // 余额、花费上限、用量上限类的 429 不重试，只重试短时限流
                        return $e->response->json('error.type') !== 'insufficient_quota'
                            && ! in_array($e->response->json('error.code'), [
                                'credit_balance_exhausted', 'organization_spend_limit_exceeded', 'project_spend_limit_exceeded',
                                'api_key_spend_limit_exceeded', 'organization_usage_limit_exceeded',
                            ], true);
                    }

                    return in_array($status, [500, 503], true);
                },
            )
            ->post('https://api.openai.com/v1/responses', $payload);

        $data = $response->json();
        if (!is_array($data)) {
            throw new RuntimeException('上游响应不是 JSON 对象');
        }

        return [
            'text' => ResponseText::extract($data),
            'response_id' => $data['id'] ?? null,
            'model' => $data['model'] ?? null,
            'usage' => $data['usage'] ?? null,
            'request_id' => $response->header('x-request-id'),
            'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }
}
