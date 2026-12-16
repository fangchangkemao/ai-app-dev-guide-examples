<?php

namespace Tests\Feature\Ch07;

use App\Agent\AgentRunner;
use App\Jobs\AdvanceAgentRun;
use App\Models\AgentRun;
use App\Models\RefundRequest;
use App\Tools\ToolRegistry;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/** 第 7 章 AI Agent：上限、停止条件、工具分级、每步记录、中断后恢复。 */
class AgentRunnerTest extends AgentTestCase
{
    private function runner(): AgentRunner
    {
        return app(AgentRunner::class);
    }

    public function test_tool_definitions_file_is_in_sync(): void
    {
        $registry = (new \ReflectionProperty(AgentRunner::class, 'tools'))->getValue($this->runner());
        $file = base_path('../ch07-agent/tools.json');

        $this->assertInstanceOf(ToolRegistry::class, $registry);
        $this->assertSame($registry->definitions(), json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_read_only_tools_run_directly_and_side_effects_wait_for_a_person(): void
    {
        $user = $this->buyer();
        $this->fakeModel($this->lookup(), $this->refund());

        $run = $this->runner()->advance($this->startRun($user));

        $this->assertSame(AgentRun::WAITING, $run->status);
        $this->assertSame(['model', 'tool:lookup_course_purchase', 'model', 'wait:create_refund_request'], $run->events());
        $this->assertSame('为课程 '.self::SLUG.' 提交退款申请，原因：买重了', $run->pending_call['summary']);
        // 查询已经执行并把结果交给了模型；写入还没有发生
        $this->assertTrue($this->toolOutputs(1)['call_1']['purchased']);
        $this->assertSame(0, RefundRequest::count());
        Http::assertSentCount(2);
    }

    public function test_approval_executes_the_pending_call_and_the_run_finishes(): void
    {
        $user = $this->buyer();
        $this->fakeModel($this->lookup(), $this->refund(), $this->text('退款申请已提交，等待审核。'));
        $run = $this->runner()->advance($this->startRun($user));

        $this->runner()->confirm($run, true);
        $this->runner()->advance($run);

        $this->assertSame([AgentRun::COMPLETED, '退款申请已提交，等待审核。', null], [$run->status, $run->answer, $run->pending_call]);
        $this->assertSame(['user_id' => $user->id, 'course_slug' => self::SLUG, 'reason' => '买重了', 'status' => 'pending_review'],
            RefundRequest::query()->sole()->only(['user_id', 'course_slug', 'reason', 'status']));
        $this->assertSame('pending_review', $this->toolOutputs(2)['call_2']['status']);
        // 三次调用，每次 1000 输入 + 100 输出：3 × (1000×1 + 100×4) / 1,000,000
        $this->assertSame([3, 3000, 300], [$run->model_calls, $run->input_tokens, $run->output_tokens]);
        $this->assertEqualsWithDelta(0.0042, $run->cost_usd, 1e-12);
    }

    public function test_rejection_executes_nothing_and_tells_the_model(): void
    {
        $this->fakeModel($this->lookup(), $this->refund(), $this->text('好的，没有提交。'));
        $run = $this->runner()->advance($this->startRun($this->buyer()));

        $this->runner()->confirm($run, false);
        $this->runner()->advance($run);

        $this->assertSame(0, RefundRequest::count());
        $this->assertSame(['error' => AgentRunner::REJECTED], $this->toolOutputs(2)['call_2']);
        $this->assertSame(AgentRun::COMPLETED, $run->status);
        $this->assertContains('confirm:rejected', $run->events());
    }

    public function test_a_request_that_cannot_succeed_is_refused_without_asking_anyone(): void
    {
        $this->fakeModel($this->refund('call_1'), $this->text('购买已超过 7 天。'));

        $run = $this->runner()->advance($this->startRun($this->buyer('2026-11-10 09:00:00')));

        $this->assertSame(AgentRun::COMPLETED, $run->status);
        $this->assertSame(['error' => '购买已超过 7 天，不能申请退款'], $this->toolOutputs(1)['call_1']);
        $this->assertNotContains('wait:create_refund_request', $run->events());
    }

    public function test_the_tool_checks_again_at_execution_time(): void
    {
        $user = $this->buyer();
        $this->fakeModel($this->refund('call_1'), $this->text('已经有一条申请了。'));
        $run = $this->runner()->advance($this->startRun($user));
        // 等待确认期间，用户从别处提交了申请
        RefundRequest::create(['user_id' => $user->id, 'course_slug' => self::SLUG, 'reason' => '别处提交']);

        $this->runner()->confirm($run, true);
        $this->runner()->advance($run);

        $this->assertSame(1, RefundRequest::count());
        $this->assertSame(['error' => '这门课程已经有退款申请'], $this->toolOutputs(1)['call_1']);
    }

    public function test_confirming_twice_is_refused(): void
    {
        $this->fakeModel($this->refund('call_1'));
        $run = $this->runner()->advance($this->startRun($this->buyer()));
        $this->runner()->confirm($run, true);

        $this->expectExceptionMessage('没有等待确认的操作');
        $this->runner()->confirm($run, true);
    }

    public function test_stops_at_the_model_call_limit(): void
    {
        config(['services.agent.max_steps' => 2]);
        $this->fakeModel($this->lookup('call_1', 'course-1'), $this->lookup('call_2', 'course-2'));

        $run = $this->runner()->advance($this->startRun($this->buyer()));

        $this->assertSame([AgentRun::STOPPED, 'max_steps', null], [$run->status, $run->stop_reason, $run->answer]);
        Http::assertSentCount(2);
    }

    public function test_stops_when_the_cost_limit_is_reached(): void
    {
        config(['services.agent.max_cost_usd' => 0.002]); // 一次调用估算 0.0014
        $this->fakeModel($this->lookup('call_1', 'course-1'), $this->lookup('call_2', 'course-2'));

        $run = $this->runner()->advance($this->startRun($this->buyer()));

        $this->assertSame([AgentRun::STOPPED, 'budget'], [$run->status, $run->stop_reason]);
        $this->assertEqualsWithDelta(0.0028, $run->cost_usd, 1e-12);
        Http::assertSentCount(2);
    }

    public function test_cached_input_is_priced_separately(): void
    {
        $usage = ['input_tokens' => 1000, 'input_tokens_details' => ['cached_tokens' => 600], 'output_tokens' => 100];
        $this->fakeModel($this->text('你好。', $usage));

        $run = $this->runner()->advance($this->startRun($this->buyer()));

        // (400×1 + 600×0.1 + 100×4) / 1,000,000
        $this->assertEqualsWithDelta(0.00086, $run->cost_usd, 1e-12);
    }

    public function test_stops_when_usage_is_unknown_instead_of_counting_it_as_zero(): void
    {
        $this->fakeModel($this->toolCall('lookup_course_purchase', ['course_slug' => self::SLUG], 'call_1', usage: null));

        $run = $this->runner()->advance($this->startRun($this->buyer()));

        $this->assertSame([AgentRun::STOPPED, 'cost_unknown'], [$run->status, $run->stop_reason]);
        Http::assertSentCount(1);
    }

    public function test_stops_when_the_model_repeats_a_call_that_already_has_a_result(): void
    {
        $this->fakeModel($this->lookup('call_1'), $this->lookup('call_2'));

        $run = $this->runner()->advance($this->startRun($this->buyer()));

        $this->assertSame([AgentRun::STOPPED, 'repeated_call'], [$run->status, $run->stop_reason]);
    }

    public function test_stops_on_an_incomplete_response(): void
    {
        $this->fakeModel(['status' => 'incomplete', 'usage' => self::USAGE, 'output' => []]);

        $run = $this->runner()->advance($this->startRun($this->buyer()));

        $this->assertSame([AgentRun::STOPPED, 'incomplete'], [$run->status, $run->stop_reason]);
    }

    public function test_model_mistakes_go_back_to_the_model_as_errors(): void
    {
        $this->fakeModel(
            $this->toolCall('delete_account', [], 'call_1'),
            $this->toolCall('create_refund_request', ['course_slug' => self::SLUG, 'reason' => '买重了', 'user_id' => 99], 'call_2'),
            $this->text('无法处理。'),
        );

        $run = $this->runner()->advance($this->startRun($this->buyer()));

        $this->assertSame(AgentRun::COMPLETED, $run->status);
        $this->assertSame(['call_1' => ['error' => '未知工具'], 'call_2' => ['error' => '包含未定义的参数']], $this->toolOutputs(2));
    }

    public function test_every_step_is_recorded(): void
    {
        $this->fakeModel($this->lookup(), $this->text('你在 2026-12-07 购买了这门课。'));

        $run = $this->runner()->advance($this->startRun($this->buyer()));

        $steps = $run->steps()->get();
        $this->assertSame(['model', 'tool', 'model'], $steps->pluck('type')->all());
        $this->assertSame(['lookup_course_purchase'], $steps[0]->detail['tool_calls']);
        $this->assertEqualsWithDelta(0.0014, $steps[0]->detail['cost_usd'], 1e-12);
        $this->assertSame(['tool' => 'lookup_course_purchase', 'ok' => true], $steps[1]->detail);
    }

    public function test_a_failed_step_is_retried_from_the_saved_state(): void
    {
        $user = $this->buyer();
        Http::fake(['api.openai.com/v1/responses' => Http::sequence()
            ->push($this->lookup())
            ->push(['error' => ['message' => 'overloaded']], 500)
            ->push($this->text('你在 2026-12-07 购买了这门课。'))]);
        $run = $this->startRun($user);

        try {
            $this->runner()->advance($run);
            $this->fail('第二次模型调用应当失败');
        } catch (RequestException) {
        }

        // 换一个进程：只凭数据库里的状态继续
        $resumed = $this->runner()->advance(AgentRun::query()->findOrFail($run->id));

        $this->assertSame(AgentRun::COMPLETED, $resumed->status);
        // 没有从头再来：一共三次请求，第三次的输入里已经带着第一步的工具结果
        Http::assertSentCount(3);
        $this->assertSame(['call_1'], array_keys($this->toolOutputs(2)));
        $this->assertSame(['model', 'tool:lookup_course_purchase', 'model'], $resumed->events());
        $this->assertSame(2, $resumed->model_calls); // 失败的那次没有拿到用量，不计入
    }

    public function test_resumes_when_interrupted_between_the_model_reply_and_the_tool(): void
    {
        $user = $this->buyer();
        // 状态停在：模型的回复已保存，工具还没来得及执行
        $run = AgentRun::create(['user_id' => $user->id, 'status' => AgentRun::RUNNING, 'model_calls' => 1, 'input' => [
            ['role' => 'user', 'content' => '我买过这门课吗？'],
            ...$this->lookup()['output'],
        ]]);
        $this->fakeModel($this->text('你在 2026-12-07 购买了这门课。'));

        $this->runner()->advance($run);

        // 先补上工具结果，再请求模型：只请求了一次
        Http::assertSentCount(1);
        $this->assertTrue($this->toolOutputs(0)['call_1']['purchased']);
        $this->assertSame(AgentRun::COMPLETED, $run->status);
    }

    public function test_the_queue_job_advances_a_run_by_id(): void
    {
        $this->fakeModel($this->text('你好，请说明要退款的课程。'));
        $run = $this->startRun($this->buyer(), '你好');

        AdvanceAgentRun::dispatchSync($run->id);

        $this->assertSame(AgentRun::COMPLETED, $run->refresh()->status);
    }

    public function test_advancing_a_finished_run_does_nothing(): void
    {
        $this->fakeModel($this->text('完成。'));
        $run = $this->runner()->advance($this->startRun($this->buyer()));

        $this->runner()->advance($run);

        Http::assertSentCount(1);
    }
}
