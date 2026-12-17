<?php

namespace Tests\Unit\Ch09;

use App\Ai\RetryPolicy;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** 9-3：哪些失败重试、等多久。 */
class RetryPolicyTest extends TestCase
{
    private static function error(int $status, array $body = []): RequestException
    {
        return new RequestException(new Response(new Psr7Response($status, [], json_encode($body))));
    }

    public static function failures(): array
    {
        return [
            '429 短时限流' => [self::error(429, ['error' => ['type' => 'rate_limit_error', 'code' => 'slow_down']]), true],
            '429 没有 code（Rate limit reached for requests）' => [self::error(429, ['error' => ['message' => 'x']]), true],
            '429 余额用完' => [self::error(429, ['error' => ['code' => 'credit_balance_exhausted']]), false],
            '429 组织花费上限' => [self::error(429, ['error' => ['code' => 'organization_spend_limit_exceeded']]), false],
            '429 项目花费上限' => [self::error(429, ['error' => ['code' => 'project_spend_limit_exceeded']]), false],
            '429 Key 花费上限' => [self::error(429, ['error' => ['code' => 'api_key_spend_limit_exceeded']]), false],
            '429 组织用量上限' => [self::error(429, ['error' => ['code' => 'organization_usage_limit_exceeded']]), false],
            '429 额度不足（type）' => [self::error(429, ['error' => ['type' => 'insufficient_quota']]), false],
            '500' => [self::error(500), true],
            '503' => [self::error(503), true],
            '502 不在文档的错误码页里' => [self::error(502), false],
            '400' => [self::error(400), false],
            '401' => [self::error(401), false],
            '连接失败或超时' => [new ConnectionException('timeout'), false],
        ];
    }

    #[DataProvider('failures')]
    public function test_which_failures_are_retried(\Throwable $error, bool $expected): void
    {
        $this->assertSame($expected, (new RetryPolicy())->retryable($error));
    }

    public function test_backoff_upper_bound_doubles_with_each_attempt(): void
    {
        $max = new RetryPolicy(static fn (int $min, int $max): int => $max);

        $this->assertSame([1000, 2000, 4000], [$max->delayMs(1, null), $max->delayMs(2, null), $max->delayMs(3, null)]);
    }

    public function test_jitter_can_be_anywhere_down_to_zero(): void
    {
        $this->assertSame(0, (new RetryPolicy(static fn (int $min, int $max): int => $min))->delayMs(3, null));
    }

    public function test_retry_after_is_a_minimum_not_a_replacement(): void
    {
        $zero = new RetryPolicy(static fn (int $min, int $max): int => $min);
        $max = new RetryPolicy(static fn (int $min, int $max): int => $max);

        $this->assertSame(7000, $zero->delayMs(1, '7'));   // 抖动取到 0，仍等够 Retry-After
        $this->assertSame(4000, $max->delayMs(3, '2'));    // 退避比 Retry-After 长，按退避等
        $this->assertSame(0, $zero->delayMs(1, 'Wed, 21 Oct 2026 07:28:00 GMT')); // 只认秒数
    }
}
