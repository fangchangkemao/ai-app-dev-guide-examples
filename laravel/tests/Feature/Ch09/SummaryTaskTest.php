<?php

namespace Tests\Feature\Ch09;

use App\Jobs\RunSummaryTask;
use App\Models\AiAuditLog;
use App\Models\SummaryTask;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** 9-2 异步处理：摘要任务进队列、状态查询、按用户的并发上限。测试环境的队列是 sync，投递即执行。 */
class SummaryTaskTest extends GatewayTestCase
{
    private const BODY = '订单支付后仍显示待支付。';

    public function test_submit_returns_202_and_the_job_fills_in_the_result(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed('支付后仍显示待支付，清缓存无效。'))]);

        $id = $this->actingAs($this->user)->postJson('/ai/summary-tasks', ['body' => self::BODY, 'updates' => ['清缓存没用。']])
            ->assertStatus(202)->json('id');

        $this->actingAs($this->user)->getJson("/ai/summary-tasks/{$id}")->assertOk()->assertExactJson(
            ['id' => $id, 'status' => 'done', 'summary' => '支付后仍显示待支付，清缓存无效。', 'source' => 'model', 'error' => null]);
        // 复用 3-5 的模板：材料是 JSON，指令里有长度上限
        Http::assertSent(fn (Request $r): bool => json_decode($r['input'], true) === ['body' => self::BODY, 'updates' => ['清缓存没用。']]
            && str_contains($r['instructions'], '最多 60 个字符'));
        $this->assertSame(["summary_task:{$id}"], AiAuditLog::query()->sole()->sources);
    }

    public function test_request_returns_before_the_job_runs_on_a_real_queue(): void
    {
        Queue::fake();
        Http::fake();

        $this->actingAs($this->user)->postJson('/ai/summary-tasks', ['body' => self::BODY])
            ->assertStatus(202)->assertJsonPath('status', 'queued')->assertJsonPath('summary', null);

        Queue::assertPushed(RunSummaryTask::class, 1);
        Http::assertNothingSent();
    }

    public function test_per_user_cap_on_unfinished_tasks(): void
    {
        Queue::fake();
        $submit = fn (User $user) => $this->actingAs($user)->postJson('/ai/summary-tasks', ['body' => self::BODY]);

        $submit($this->user)->assertStatus(202);
        $submit($this->user)->assertStatus(202);
        $submit($this->user)->assertStatus(429);                 // 上限是 2
        $submit(User::factory()->create())->assertStatus(202);   // 别的用户不受影响
        Queue::assertPushed(RunSummaryTask::class, 3);

        // 其中一个完成后名额放出来
        SummaryTask::query()->where('user_id', $this->user->id)->first()->update(['status' => SummaryTask::DONE]);
        $submit($this->user)->assertStatus(202);
        $submit($this->user)->assertStatus(429);

        // 超过 15 分钟还没结束的任务不再占名额
        Carbon::setTestNow('2026-12-17 10:16:00');
        $submit($this->user)->assertStatus(202);
    }

    public function test_only_the_owner_can_read_a_task(): void
    {
        $task = SummaryTask::query()->create(['user_id' => $this->user->id, 'status' => 'done', 'body' => self::BODY, 'updates' => []]);

        $this->actingAs(User::factory()->create())->getJson("/ai/summary-tasks/{$task->id}")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson("/ai/summary-tasks/{$task->id}")->assertUnauthorized();
    }

    public function test_upstream_failure_marks_the_task_failed(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([], 401)]);

        $this->actingAs($this->user)->postJson('/ai/summary-tasks', ['body' => self::BODY])
            ->assertStatus(202)->assertJsonPath('status', 'failed')->assertJsonPath('error', 'http_401');
    }

    public function test_summary_that_fails_the_format_check_is_not_stored(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed("摘要：第一行\n第二行"))]);

        $this->actingAs($this->user)->postJson('/ai/summary-tasks', ['body' => self::BODY])
            ->assertJsonPath('status', 'done')->assertJsonPath('summary', null);
    }

    public function test_a_task_delivered_twice_calls_the_model_once(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed('支付后仍显示待支付。'))]);
        $task = SummaryTask::query()->create(['user_id' => $this->user->id, 'status' => 'queued', 'body' => self::BODY, 'updates' => []]);

        RunSummaryTask::dispatch($task->id);
        RunSummaryTask::dispatch($task->id);

        Http::assertSentCount(1);
    }

    public function test_job_exception_marks_the_task_failed(): void
    {
        $task = SummaryTask::query()->create(['user_id' => $this->user->id, 'status' => 'running', 'body' => self::BODY, 'updates' => []]);

        (new RunSummaryTask($task->id))->failed(new \RuntimeException('boom'));

        $this->assertSame(['failed', 'job_failed'], [$task->refresh()->status, $task->error]);
    }
}
