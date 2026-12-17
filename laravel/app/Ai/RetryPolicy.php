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
 *   429 分几种，其中「Credit balance exhausted」的 error.code 是 credit_balance_exhausted，文档写明这类错误的 error.type 仍可能是 insufficient_quota。
 * - https://developers.openai.com/api/docs/guides/rate-limits ：Retry-After 是重试前至少要等的秒数；
 *   重试间隔按指数增长并加随机抖动。
 *
 * 2-5 的写法还重试 502，上面两页的错误表里没有 502，这里不重试它。
 */
final class RetryPolicy
{
    private const BASE_MS = 500;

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
            // 余额或额度类的 429 不重试（2-5 已是这个做法）
            return $error->response->json('error.type') !== 'insufficient_quota'
                && $error->response->json('error.code') !== 'credit_balance_exhausted';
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
