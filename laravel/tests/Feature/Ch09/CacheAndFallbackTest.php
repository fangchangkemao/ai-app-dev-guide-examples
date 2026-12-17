<?php

namespace Tests\Feature\Ch09;

use App\Ai\AiUnavailable;
use App\Ai\ModelGateway;
use App\Models\AiCall;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** 9-4 Cache、9-9 Fallback。 */
class CacheAndFallbackTest extends GatewayTestCase
{
    private function fakeByModel(array $byModel): void
    {
        Http::fake(fn (Request $r) => $byModel[$r['model']]());
    }

    public function test_tasks_without_a_scope_are_never_cached(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed('一句话。'))]);

        app(ModelGateway::class)->run($this->task(), $this->user->id);
        app(ModelGateway::class)->run($this->task(), $this->user->id);

        Http::assertSentCount(2);
    }

    public function test_same_scope_shares_the_result_across_users(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed('一句话。'))]);
        $other = User::factory()->create();

        app(ModelGateway::class)->run($this->task(['cacheScope' => 'public']), $this->user->id);
        $second = app(ModelGateway::class)->run($this->task(['cacheScope' => 'public']), $other->id);

        Http::assertSentCount(1);
        $this->assertSame(['一句话。', 'cache', null], [$second->text, $second->source, $second->model]);
        $this->assertSame(['ok', 'cache'], AiCall::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_scoped_content_is_not_shared_between_users(): void
    {
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push($this->completed('给甲的结果。'))
            ->push($this->completed('给乙的结果。'))]);
        $other = User::factory()->create();

        $a = app(ModelGateway::class)->run($this->task(['cacheScope' => 'user:'.$this->user->id]), $this->user->id);
        $b = app(ModelGateway::class)->run($this->task(['cacheScope' => 'user:'.$other->id]), $other->id);

        // 输入一字不差，范围不同：各请求一次，各拿各的
        Http::assertSentCount(2);
        $this->assertSame(['给甲的结果。', '给乙的结果。'], [$a->text, $b->text]);
    }

    public function test_model_prompt_version_or_input_change_misses_the_cache(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed('一句话。'))]);
        $gateway = app(ModelGateway::class);
        $gateway->run($this->task(['cacheScope' => 'public']), $this->user->id);

        $gateway->run($this->task(['cacheScope' => 'public', 'promptVersion' => 'demo-v2']), $this->user->id);
        $gateway->run($this->task(['cacheScope' => 'public', 'input' => '另一份材料']), $this->user->id);
        config(['services.openai.model' => 'new-model']);
        $gateway->run($this->task(['cacheScope' => 'public']), $this->user->id);

        Http::assertSentCount(4);
    }

    public function test_result_that_fails_the_task_check_is_not_cached(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed("第一行\n第二行"))]);
        $task = fn () => $this->task(['cacheScope' => 'public', 'check' => fitsCard(...)]);

        $first = app(ModelGateway::class)->run($task(), $this->user->id);
        app(ModelGateway::class)->run($task(), $this->user->id);

        $this->assertFalse($first->passedCheck);
        Http::assertSentCount(2);
    }

    public function test_fallback_model_is_used_after_the_main_model_keeps_failing(): void
    {
        config(['services.ai.fallback_model' => 'backup-model']);
        $this->fakeByModel([
            'main-model' => fn () => Http::response([], 503),
            'backup-model' => fn () => Http::response($this->completed('备用模型的结果。')),
        ]);

        $result = app(ModelGateway::class)->run($this->task(), $this->user->id);

        $this->assertSame(['备用模型的结果。', 'model', 'backup-model'], [$result->text, $result->source, $result->model]);
        $call = AiCall::query()->sole();
        $this->assertSame(['ok', 'backup-model', 4], [$call->status, $call->model, $call->attempts]); // 主模型 3 次 + 备用 1 次
    }

    public function test_fallback_model_is_used_after_a_timeout(): void
    {
        config(['services.ai.fallback_model' => 'backup-model']);
        $this->fakeByModel([
            'main-model' => fn () => Http::failedConnection(),
            'backup-model' => fn () => Http::response($this->completed('备用模型的结果。')),
        ]);

        $this->assertSame('backup-model', app(ModelGateway::class)->run($this->task(), $this->user->id)->model);
        Http::assertSentCount(2);
    }

    public function test_fallback_is_skipped_when_another_model_would_fail_the_same_way(): void
    {
        config(['services.ai.fallback_model' => 'backup-model']);
        Http::fake(['api.openai.com/*' => Http::response([], 401)]);

        $this->expectException(AiUnavailable::class);
        try {
            app(ModelGateway::class)->run($this->task(), $this->user->id);
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_spend_limit_429_is_sent_once_and_does_not_reach_the_fallback_model(): void
    {
        config(['services.ai.fallback_model' => 'backup-model']);
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['code' => 'project_spend_limit_exceeded']], 429)]);

        try {
            app(ModelGateway::class)->run($this->task(), $this->user->id);
            $this->fail('应当抛出 AiUnavailable');
        } catch (AiUnavailable $e) {
            $this->assertSame('http_429', $e->reason);
        }
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $r): bool => $r['model'] === 'backup-model');
    }

    public function test_fallback_result_is_not_cached(): void
    {
        config(['services.ai.fallback_model' => 'backup-model']);
        $mainDown = true;
        $this->fakeByModel([
            'main-model' => function () use (&$mainDown) {
                return $mainDown ? Http::failedConnection() : Http::response($this->completed('主模型的结果。'));
            },
            'backup-model' => fn () => Http::response($this->completed('备用模型的结果。')),
        ]);
        $task = fn () => $this->task(['cacheScope' => 'public']);

        $this->assertSame('备用模型的结果。', app(ModelGateway::class)->run($task(), $this->user->id)->text);
        $mainDown = false;
        $this->assertSame('主模型的结果。', app(ModelGateway::class)->run($task(), $this->user->id)->text);
    }

    public function test_degrades_to_a_result_without_the_model_when_everything_fails(): void
    {
        config(['services.ai.fallback_model' => 'backup-model']);
        Http::fake(['api.openai.com/*' => Http::failedConnection()]);

        $result = app(ModelGateway::class)->run($this->task(['degrade' => fn (): string => '只显示标题']), $this->user->id);

        $this->assertSame(['只显示标题', 'degraded', null], [$result->text, $result->source, $result->model]);
        $call = AiCall::query()->sole();
        $this->assertSame(['failed', true, 'timeout', 2], [$call->status, $call->degraded, $call->error_type, $call->attempts]);
    }

    public function test_unusable_response_degrades_too(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['id' => 'resp_x', 'status' => 'incomplete', 'output' => []])]);

        $result = app(ModelGateway::class)->run($this->task(['degrade' => fn (): string => '只显示标题']), $this->user->id);

        $this->assertSame('degraded', $result->source);
        $this->assertSame('unusable_response', AiCall::query()->sole()->error_type);
    }
}
