<?php

namespace Tests\Feature\Ch09;

use App\Ai\AiUnavailable;
use App\Ai\ModelGateway;
use App\Models\AiCall;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** 9-1、9-3：统一调用层上的超时、重试与总截止时间。 */
class RetryAndDeadlineTest extends GatewayTestCase
{
    public function test_task_parameters_become_the_request(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed('一句话。'))]);

        $result = app(ModelGateway::class)->run($this->task(['maxOutputTokens' => 300]), $this->user->id);

        $this->assertSame(['一句话。', 'model', 'main-model'], [$result->text, $result->source, $result->model]);
        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://api.openai.com/v1/responses'
            && $r['model'] === 'main-model' && $r['instructions'] === '把材料概括成一句话。'
            && $r['max_output_tokens'] === 300 && $r['store'] === false && $r->hasHeader('Authorization', 'Bearer test-key'));
    }

    public function test_retry_waits_at_least_retry_after(): void
    {
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push(['error' => ['code' => 'slow_down']], 429, ['Retry-After' => '5'])
            ->push($this->completed('一句话。'))]);

        app(ModelGateway::class)->run($this->task(), $this->user->id);

        // 第 1 次失败后的退避上限是 1 秒，Retry-After 是 5 秒：等 5 秒
        Sleep::assertSequence([Sleep::for(5000)->milliseconds()]);
        $this->assertSame(2, AiCall::query()->sole()->attempts);
    }

    public function test_gives_up_after_max_attempts(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([], 503)]);

        try {
            app(ModelGateway::class)->run($this->task(), $this->user->id);
            $this->fail('应当抛出 AiUnavailable');
        } catch (AiUnavailable $e) {
            $this->assertSame('http_503', $e->reason);
        }
        Http::assertSentCount(3);
        Sleep::assertSequence([Sleep::for(1000)->milliseconds(), Sleep::for(2000)->milliseconds()]);
    }

    public function test_non_retryable_errors_are_sent_once(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['type' => 'insufficient_quota']], 429)]);

        $this->expectException(AiUnavailable::class);
        try {
            app(ModelGateway::class)->run($this->task(), $this->user->id);
        } finally {
            Http::assertSentCount(1);
            Sleep::assertNeverSlept();
        }
    }

    public function test_stops_when_waiting_would_pass_the_deadline(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([], 429, ['Retry-After' => '30'])]);

        try {
            app(ModelGateway::class)->run($this->task(['deadlineSeconds' => 20]), $this->user->id);
            $this->fail('应当抛出 AiUnavailable');
        } catch (AiUnavailable $e) {
            $this->assertSame('deadline', $e->reason);
        }
        Http::assertSentCount(1);   // 等 30 秒会超过 20 秒的截止时间：不等，也不再发
        Sleep::assertNeverSlept();
    }

    public function test_total_time_is_bounded_by_the_deadline_across_retries(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([], 500, ['Retry-After' => '4'])]);

        try {
            app(ModelGateway::class)->run($this->task(['deadlineSeconds' => 7]), $this->user->id);
        } catch (AiUnavailable $e) {
            $this->assertSame('deadline', $e->reason);
        }
        // 第 1 次失败等 4 秒（剩 3 秒），第 2 次失败后再等 4 秒会超时：停
        Http::assertSentCount(2);
        Sleep::assertSequence([Sleep::for(4000)->milliseconds()]);
    }

    public function test_request_timeout_shrinks_to_the_time_left(): void
    {
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'];

            return count($timeouts) === 1
                ? Http::response([], 500, ['Retry-After' => '50'])
                : Http::response($this->completed('一句话。'));
        });

        app(ModelGateway::class)->run($this->task(['timeoutSeconds' => 30, 'deadlineSeconds' => 60]), $this->user->id);

        $this->assertSame([30, 10], $timeouts); // 等了 50 秒后只剩 10 秒
    }

    public function test_connection_failure_is_not_retried_on_the_same_model(): void
    {
        Http::fake(['api.openai.com/*' => Http::failedConnection()]);

        try {
            app(ModelGateway::class)->run($this->task(), $this->user->id);
            $this->fail('应当抛出 AiUnavailable');
        } catch (AiUnavailable $e) {
            $this->assertSame('timeout', $e->reason);
        }
        Http::assertSentCount(1);
    }
}
