<?php

namespace Tests\Feature\Ch02;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 2-3「第一个 AI API 应用」：POST /ai/summary。
 * 控制器自 2-5 起注入 RetryingPostSummary，所以短暂失败会重试，最终失败仍是统一的 502。
 * 全部用 Http::fake()，不需要 Key，也不会发出真实请求。
 */
class PostSummaryTest extends TestCase
{
    use RefreshDatabase;

    private const POST = '升级后数据库连接失败，已检查端口，但尚未核对环境变量。';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake(); // 不真的等待退避时间
        config(['services.openai.key' => 'test-key', 'services.openai.model' => 'test-model']);
    }

    private function completed(string $text): array
    {
        return [
            'id' => 'resp_test_1',
            'status' => 'completed',
            'model' => 'test-model',
            'output' => [
                ['type' => 'reasoning', 'summary' => []],
                ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]],
            ],
            'usage' => ['input_tokens' => 30, 'output_tokens' => 20, 'total_tokens' => 50],
        ];
    }

    public function test_returns_summary_text_and_sends_expected_request(): void
    {
        Http::fake([
            'api.openai.com/v1/responses' => Http::response($this->completed("1. 连接失败\n2. 已查端口\n3. 未核对环境变量"), 200, ['x-request-id' => 'req_test_1']),
        ]);

        $this->actingAs(User::factory()->create())
            ->postJson('/ai/summary', ['post' => self::POST])
            ->assertOk()
            ->assertExactJson(['text' => "1. 连接失败\n2. 已查端口\n3. 未核对环境变量"]);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.openai.com/v1/responses'
                && $request->hasHeader('Authorization', 'Bearer test-key')
                && $request['model'] === 'test-model'
                && $request['input'] === self::POST
                && $request['max_output_tokens'] === 2048
                && $request['store'] === false
                && str_contains($request['instructions'], '三个中文要点');
        });
    }

    public function test_upstream_error_becomes_unified_502_without_leaking_body(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'upstream secret detail']], 500)]);

        $this->actingAs(User::factory()->create())
            ->postJson('/ai/summary', ['post' => self::POST])
            ->assertStatus(502)
            ->assertExactJson(['error' => '摘要暂时无法生成，请稍后重试。']);

        Http::assertSentCount(3); // 2-5：临时的服务端错误最多尝试 3 次，仍失败才返回错误
    }

    public function test_short_rate_limit_is_retried_and_the_user_gets_the_summary(): void
    {
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push(['error' => ['code' => 'rate_limit_exceeded']], 429)
            ->push($this->completed('重试后成功'))]);

        $this->actingAs(User::factory()->create())
            ->postJson('/ai/summary', ['post' => self::POST])
            ->assertOk()
            ->assertExactJson(['text' => '重试后成功']);

        Http::assertSentCount(2);
    }

    public static function errorsThatWaitingCannotFix(): array
    {
        return [
            '额度不足' => [429, ['error' => ['type' => 'insufficient_quota']]],
            '请求有误' => [400, []],
            '密钥无效' => [401, []],
        ];
    }

    #[DataProvider('errorsThatWaitingCannotFix')]
    public function test_errors_that_waiting_cannot_fix_fail_at_once_with_the_same_502(int $status, array $body): void
    {
        Http::fake(['api.openai.com/*' => Http::response($body, $status)]);

        $this->actingAs(User::factory()->create())
            ->postJson('/ai/summary', ['post' => self::POST])
            ->assertStatus(502)
            ->assertExactJson(['error' => '摘要暂时无法生成，请稍后重试。']);

        Http::assertSentCount(1);
    }

    public function test_connection_failure_is_not_retried_and_returns_502(): void
    {
        Http::fake(['api.openai.com/*' => Http::failedConnection()]);

        $this->actingAs(User::factory()->create())
            ->postJson('/ai/summary', ['post' => self::POST])
            ->assertStatus(502);

        Http::assertSentCount(1);
    }

    public function test_incomplete_response_is_not_reported_as_success(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['id' => 'resp_x', 'status' => 'incomplete', 'output' => []])]);

        $this->actingAs(User::factory()->create())
            ->postJson('/ai/summary', ['post' => self::POST])
            ->assertStatus(502);
    }

    public function test_refusal_is_not_reported_as_success(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => '无法协助']]]],
        ])]);

        $this->actingAs(User::factory()->create())
            ->postJson('/ai/summary', ['post' => self::POST])
            ->assertStatus(502);
    }

    public function test_validation_rejects_empty_and_too_long_post(): void
    {
        Http::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/ai/summary', ['post' => ''])->assertStatus(422)->assertJsonValidationErrors('post');
        $this->actingAs($user)->postJson('/ai/summary', ['post' => str_repeat('字', 10001)])->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_missing_configuration_returns_502_without_calling_upstream(): void
    {
        Http::fake();
        config(['services.openai.model' => null]);

        $this->actingAs(User::factory()->create())
            ->postJson('/ai/summary', ['post' => self::POST])
            ->assertStatus(502);

        Http::assertNothingSent();
    }

    public function test_guest_is_rejected(): void
    {
        Http::fake();

        $this->postJson('/ai/summary', ['post' => self::POST])->assertUnauthorized();

        Http::assertNothingSent();
    }
}
