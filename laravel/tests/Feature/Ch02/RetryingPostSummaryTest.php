<?php

namespace Tests\Feature\Ch02;

use App\Services\RetryingPostSummary;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * 2-5「API 错误处理」：只重试短时限流和临时的服务端错误。
 */
class RetryingPostSummaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake(); // 不真的等待退避时间
        config(['services.openai.key' => 'test-key', 'services.openai.model' => 'test-model']);
    }

    private function ok(string $text = '摘要'): array
    {
        return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]];
    }

    public function test_retries_rate_limit_then_succeeds(): void
    {
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429)
            ->push($this->ok('第二次成功'))]);

        $this->assertSame('第二次成功', app(RetryingPostSummary::class)->summarize('帖子')['text']);
        Http::assertSentCount(2);
    }

    public function test_retries_temporary_server_errors_at_most_three_attempts(): void
    {
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push([], 500)->push([], 503)->push([], 503)->push($this->ok())]);

        try {
            app(RetryingPostSummary::class)->summarize('帖子');
            $this->fail('第三次仍失败时应抛出异常');
        } catch (RequestException $e) {
            $this->assertSame(503, $e->response->status());
        }
        Http::assertSentCount(3);
    }

    public static function notRetried(): array
    {
        return [
            'type insufficient_quota' => [429, ['type' => 'insufficient_quota']],
            'credit_balance_exhausted' => [429, ['code' => 'credit_balance_exhausted']],
            'organization_spend_limit_exceeded' => [429, ['code' => 'organization_spend_limit_exceeded']],
            'project_spend_limit_exceeded' => [429, ['code' => 'project_spend_limit_exceeded']],
            'api_key_spend_limit_exceeded' => [429, ['code' => 'api_key_spend_limit_exceeded']],
            'organization_usage_limit_exceeded' => [429, ['code' => 'organization_usage_limit_exceeded']],
            '502（错误码页里没有）' => [502, []],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notRetried')]
    public function test_does_not_retry_billing_limits_or_502(int $status, array $error): void
    {
        Http::fake(['api.openai.com/*' => Http::sequence()->push(['error' => $error], $status)->push($this->ok())]);

        $this->expectException(RequestException::class);
        try {
            app(RetryingPostSummary::class)->summarize('帖子');
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_the_not_retried_codes_match_the_chapter_9_policy(): void
    {
        $source = file_get_contents(app_path('Services/RetryingPostSummary.php'));
        foreach (\App\Ai\RetryPolicy::NOT_RETRIED_429_CODES as $code) {
            $this->assertStringContainsString("'{$code}'", $source);
        }
    }

    public function test_does_not_retry_client_errors(): void
    {
        Http::fake(['api.openai.com/*' => Http::sequence()->push([], 400)->push($this->ok())]);

        $this->expectException(RequestException::class);
        try {
            app(RetryingPostSummary::class)->summarize('帖子');
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_does_not_retry_connection_failures(): void
    {
        Http::fake(['api.openai.com/*' => Http::failedConnection()]);

        $this->expectException(ConnectionException::class);
        try {
            app(RetryingPostSummary::class)->summarize('帖子');
        } finally {
            Http::assertSentCount(1);
        }
    }
}
