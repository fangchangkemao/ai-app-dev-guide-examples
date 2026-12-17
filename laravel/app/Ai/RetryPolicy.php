<?php

namespace App\Ai;

use Closure;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * 9-3 Timeout 与 Retry：哪些失败值得再试、再试之前等多久。只做判断和计算，不发请求、不睡眠。
 *
 * 依据是 OpenAI 的两页文档（2026-12-17 查阅）：
 * - https://developers.openai.com/api/docs/guides/error-codes ：500 建议稍等后重试；503 建议有 Retry-After 时照它等待后重试；
 *   429 的表里有 7 行。给了 error.code、处理办法是加余额或调上限的有 5 行（见 NOT_RETRIED_429_CODES）；
 *   页面另写明账单类错误的 error.type 仍可能是 insufficient_quota。其余两行（Rate limit reached for requests、Slow down）
 *   的处理办法是放慢并遵守 Retry-After。
 * - https://developers.openai.com/api/docs/guides/rate-limits ：Retry-After 是重试前至少要等的秒数；
 *   重试间隔按指数增长并加随机抖动。
 *
 * 错误码页里没有出现 502，这里不重试它。2-5 的 RetryingPostSummary 用的是同一组条件。
 */
final class RetryPolicy
{
    private const BASE_MS = 500;

    /** 错误码页 429 各行给出的 error.code 里，不靠等待解决的 5 个（名称按页面原文） */
    public const NOT_RETRIED_429_CODES = [
        'credit_balance_exhausted',          // Credit balance exhausted
        'organization_spend_limit_exceeded', // Organization spend limit reached
        'project_spend_limit_exceeded',      // Project spend limit reached
        'api_key_spend_limit_exceeded',      // API key spend limit reached
        'organization_usage_limit_exceeded', // Organization usage limit reached
    ];

    /** @param (Closure(int, int): int)|null $random 取 [min, max] 内的随机整数；测试里换成固定值 */
    public function __construct(private readonly ?Closure $random = null)
    {
    }

    public function retryable(Throwable $error): bool
    {
        if (! $error instanceof RequestException) {
            return false; // 连接失败或读取超时：与 2-5 相同，不在同一个模型上自动重试
        }
        $status = $error->response->status();
        if ($status === 429) {
            // 余额、花费上限、用量上限类的 429 不重试；RetryingCaller 对不重试的失败也不换备用模型
            return $error->response->json('error.type') !== 'insufficient_quota'
                && ! in_array($error->response->json('error.code'), self::NOT_RETRIED_429_CODES, true);
        }

        return in_array($status, [500, 503], true);
    }

    /**
     * 第 $attempt 次失败之后等多少毫秒。
     * 退避：[0, 500 × 2^attempt] 内取随机数。响应带 Retry-After（秒）时，等待不少于它。
     */
    public function delayMs(int $attempt, ?string $retryAfter): int
    {
        $backoff = ($this->random ?? random_int(...))(0, self::BASE_MS * 2 ** $attempt);
        if ($retryAfter !== null && preg_match('/\A\d+\z/', trim($retryAfter)) === 1) {
            return max($backoff, (int) trim($retryAfter) * 1000);
        }

        return $backoff;
    }
}
