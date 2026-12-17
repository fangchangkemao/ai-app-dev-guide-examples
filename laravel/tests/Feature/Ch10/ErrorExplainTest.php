<?php

namespace Tests\Feature\Ch10;

use App\Capstone\ErrorExplainController;
use App\Models\AiCall;
use Illuminate\Support\Facades\Http;

/** 10-1 Laravel 接入 LLM：一个控制器接上调用层。 */
class ErrorExplainTest extends CapstoneTestCase
{
    private const ERROR = 'SQLSTATE[HY000] [2002] Connection refused';

    public function test_explains_an_error_through_the_gateway(): void
    {
        $this->fakeModel($this->text('数据库连接被拒绝，先确认数据库服务是否在运行。'));

        $this->actingAs($this->user)->postJson('/ai/explain-error', ['error_text' => self::ERROR])
            ->assertOk()->assertExactJson(['text' => '数据库连接被拒绝，先确认数据库服务是否在运行。']);

        $request = $this->modelRequest();
        $this->assertSame([ErrorExplainController::INSTRUCTIONS, self::ERROR, 'test-model', false],
            [$request['instructions'], $request['input'], $request['model'], $request['store']]);
        // 走了调用层：有调用记录
        $this->assertSame(['explain-error', 'ok', 'explain-error-v1'], array_values(AiCall::query()->sole()->only(['task', 'status', 'prompt_version'])));
    }

    public function test_upstream_failure_becomes_a_uniform_502(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => '上游错误正文']], 401)]);

        $this->actingAs($this->user)->postJson('/ai/explain-error', ['error_text' => self::ERROR])
            ->assertStatus(502)->assertExactJson(['error' => '暂时无法解释这段报错，请稍后重试。']);
    }

    public function test_over_quota_becomes_429_without_calling_the_model(): void
    {
        config(['services.ai.daily_calls' => ['*' => 0]]);
        Http::fake();

        $this->actingAs($this->user)->postJson('/ai/explain-error', ['error_text' => self::ERROR])->assertStatus(429);
        Http::assertNothingSent();
    }

    public function test_requires_login_and_input(): void
    {
        $this->postJson('/ai/explain-error', ['error_text' => self::ERROR])->assertUnauthorized();
        $this->actingAs($this->user)->postJson('/ai/explain-error', ['error_text' => ''])->assertStatus(422);
    }
}
