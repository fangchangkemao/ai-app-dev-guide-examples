<?php

namespace Tests\Feature\Ch09;

use App\Ai\AiUnavailable;
use App\Ai\ModelGateway;
use App\Console\Commands\AiUsage;
use App\Models\AiCall;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/** 9-10 成本管理：每日额度与用量报表。 */
class QuotaAndUsageTest extends GatewayTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['api.openai.com/*' => Http::response($this->completed('一句话。', ['input_tokens' => 1000, 'output_tokens' => 100]))]);
        config(['services.ai.price_per_million' => ['input' => 2.0, 'cached_input' => 0.5, 'output' => 8.0]]); // 每次 0.0028
    }

    private function reason(callable $run): ?string
    {
        try {
            $run();

            return null;
        } catch (AiUnavailable $e) {
            return $e->reason;
        }
    }

    public function test_calls_beyond_the_daily_limit_are_not_sent(): void
    {
        config(['services.ai.daily_calls' => ['demo' => 2, '*' => 50]]);
        $run = fn () => app(ModelGateway::class)->run($this->task(), $this->user->id);

        $this->assertSame([null, null, 'quota_calls'], [$this->reason($run), $this->reason($run), $this->reason($run)]);
        Http::assertSentCount(2);
        $this->assertSame(['ok', 'ok', 'over_quota'], AiCall::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_limit_is_per_user_per_task_and_resets_the_next_day(): void
    {
        config(['services.ai.daily_calls' => ['demo' => 1, '*' => 50]]);
        $run = fn (array $o = [], ?User $u = null) => fn () => app(ModelGateway::class)->run($this->task($o), ($u ?? $this->user)->id);
        $this->assertNull($this->reason($run()));

        $this->assertSame('quota_calls', $this->reason($run()));
        $this->assertNull($this->reason($run(['name' => 'other-task'])));       // 别的任务有自己的额度
        $this->assertNull($this->reason($run([], User::factory()->create())));  // 别的用户不受影响
        Carbon::setTestNow('2026-12-18 00:00:01');
        $this->assertNull($this->reason($run()));
    }

    public function test_cache_hits_do_not_use_up_the_quota(): void
    {
        config(['services.ai.daily_calls' => ['demo' => 1, '*' => 50]]);
        $run = fn () => app(ModelGateway::class)->run($this->task(['cacheScope' => 'public']), $this->user->id);

        $this->assertSame([null, null, null], [$this->reason($run), $this->reason($run), $this->reason($run)]);
        Http::assertSentCount(1);
    }

    public function test_daily_cost_limit_covers_all_tasks_of_a_user(): void
    {
        config(['services.ai.daily_cost_usd' => 0.005]);
        $run = fn (string $name) => fn () => app(ModelGateway::class)->run($this->task(['name' => $name]), $this->user->id);

        // 0.0028 + 0.0028 = 0.0056 ≥ 0.005：第三次不发
        $this->assertSame([null, null, 'quota_cost'], [$this->reason($run('a')), $this->reason($run('b')), $this->reason($run('c'))]);
    }

    public function test_over_quota_degrades_when_the_task_allows_it(): void
    {
        config(['services.ai.daily_calls' => ['*' => 0]]);

        $result = app(ModelGateway::class)->run($this->task(['degrade' => fn (): string => '只显示标题']), $this->user->id);

        $this->assertSame(['只显示标题', 'degraded'], [$result->text, $result->source]);
        Http::assertNothingSent();
    }

    public function test_usage_report_groups_by_user_and_task(): void
    {
        config(['services.ai.daily_calls' => ['demo' => 3, '*' => 50]]);
        $gateway = app(ModelGateway::class);
        $gateway->run($this->task(['cacheScope' => 'public']), $this->user->id);
        $gateway->run($this->task(['cacheScope' => 'public']), $this->user->id);           // 缓存命中
        $gateway->run($this->task(), $this->user->id);
        AiCall::query()->latest('id')->first()->update(['cost_usd' => null]);               // 当作一次费用未知的调用
        $gateway->run($this->task(), $this->user->id);
        $this->reason(fn () => $gateway->run($this->task(), $this->user->id));              // 超额
        $gateway->run($this->task(['name' => 'other-task']), $this->user->id);
        Carbon::setTestNow('2026-12-18 09:00:00');
        $gateway->run($this->task(), $this->user->id);                                      // 第二天，不在报表里

        $this->assertEquals([
            ['user_id' => $this->user->id, 'task' => 'demo', 'model_calls' => 3, 'cache_hits' => 1, 'over_quota' => 1,
                'input_tokens' => 3000, 'output_tokens' => 300, 'cost_usd' => 0.0056, 'cost_unknown_calls' => 1],
            ['user_id' => $this->user->id, 'task' => 'other-task', 'model_calls' => 1, 'cache_hits' => 0, 'over_quota' => 0,
                'input_tokens' => 1000, 'output_tokens' => 100, 'cost_usd' => 0.0028, 'cost_unknown_calls' => 0],
        ], AiUsage::report(Carbon::parse('2026-12-17')));

        $this->artisan('ai:usage', ['--date' => '2026-12-17', '--json' => true])
            ->expectsOutputToContain('"cost_unknown_calls": 1')->assertSuccessful();
        $this->artisan('ai:usage', ['--date' => '2026-12-01'])->assertSuccessful();
    }
}
