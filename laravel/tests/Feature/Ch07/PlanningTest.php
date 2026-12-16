<?php

namespace Tests\Feature\Ch07;

use App\Agent\AgentRunner;
use App\Agent\Planner;
use App\Exceptions\StructuredOutputException;
use App\Models\AgentRun;
use App\Models\RefundRequest;
use App\Tools\CoursePurchaseLookup;
use App\Tools\CreateRefundRequest;
use App\Tools\ToolRegistry;
use Illuminate\Support\Facades\Http;

/** 7-4 Planning：先列计划，代码检查，通过了才执行。 */
class PlanningTest extends AgentTestCase
{
    private const REFUND_PLAN = [
        ['tool' => 'lookup_course_purchase', 'purpose' => '确认购买记录和购买日期'],
        ['tool' => 'create_refund_request', 'purpose' => '提交退款申请'],
        ['tool' => 'reply', 'purpose' => '告诉用户结果'],
    ];

    private const LOOKUP_ONLY_PLAN = [
        ['tool' => 'lookup_course_purchase', 'purpose' => '确认是否买过'],
        ['tool' => 'reply', 'purpose' => '告诉用户结果'],
    ];

    private function tools(): ToolRegistry
    {
        return new ToolRegistry(new CoursePurchaseLookup(), new CreateRefundRequest());
    }

    private function planResponse(array $steps, ?array $usage = self::USAGE): array
    {
        return $this->text(json_encode(['steps' => $steps], JSON_UNESCAPED_UNICODE), $usage);
    }

    public static function badPlans(): array
    {
        $reply = ['tool' => 'reply', 'purpose' => '回复'];
        $lookup = ['tool' => 'lookup_course_purchase', 'purpose' => '查'];
        $refund = ['tool' => 'create_refund_request', 'purpose' => '退'];

        return [
            '不是列表' => [['steps' => 'lookup'], '计划必须是非空的步骤列表'],
            '空计划' => [['steps' => []], '计划必须是非空的步骤列表'],
            '缺目的' => [['steps' => [['tool' => 'reply', 'purpose' => ' ']]], '每一步都要有 tool 和 purpose'],
            '不存在的工具' => [['steps' => [['tool' => 'delete_user', 'purpose' => '删'], $reply]], '第 1 步用了不存在的工具'],
            '没有以 reply 结束' => [['steps' => [$lookup]], 'reply 必须是最后一步，且只出现一次'],
            'reply 出现两次' => [['steps' => [$reply, $lookup, $reply]], 'reply 必须是最后一步，且只出现一次'],
            '没查就写' => [['steps' => [$refund, $reply]], '第 1 步有副作用，之前必须先有查询'],
            '步数太多' => [['steps' => [$lookup, $lookup, $lookup, $lookup, $lookup, $reply]], '计划超过 5 步'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badPlans')]
    public function test_plan_check_rejects(array $plan, string $error): void
    {
        $this->assertContains($error, Planner::errors($plan, $this->tools(), 5));
    }

    public function test_plan_check_accepts_a_read_then_write_then_reply_plan(): void
    {
        $this->assertSame([], Planner::errors(['steps' => self::REFUND_PLAN], $this->tools(), 5));
        $this->assertSame([], Planner::errors(['steps' => [['tool' => 'reply', 'purpose' => '寒暄，直接回复']]], $this->tools(), 5));
    }

    public function test_a_planned_run_carries_the_plan_into_every_model_call(): void
    {
        $user = $this->buyer();
        $this->fakeModel($this->planResponse(self::REFUND_PLAN), $this->lookup(), $this->refund());

        $run = app(AgentRunner::class)->startWithPlan($user, '我 3 天前买了这门课，买重了，想退款。');
        $this->assertSame(self::REFUND_PLAN, $run->plan);
        app(AgentRunner::class)->advance($run);

        $this->assertSame(AgentRun::WAITING, $run->status);
        $this->assertSame(['plan', 'model', 'tool:lookup_course_purchase', 'model', 'wait:create_refund_request'], $run->events());
        // 计划那一次也算模型调用，也算钱：3 次 × (1000 × 1.0 + 100 × 4.0) / 1e6
        $this->assertSame(3, $run->model_calls);
        $this->assertEqualsWithDelta(0.0042, $run->cost_usd, 1e-9);

        $planning = Http::recorded()[0][0];
        $this->assertSame(Planner::INSTRUCTIONS, $planning['instructions']);
        $this->assertSame(['lookup_course_purchase', 'create_refund_request', 'reply'],
            $planning['text']['format']['schema']['properties']['steps']['items']['properties']['tool']['enum']);
        $this->assertArrayNotHasKey('tools', $planning->data()); // 计划阶段不给工具，模型想执行也执行不了

        $executing = Http::recorded()[1][0];
        $this->assertStringStartsWith(AgentRunner::INSTRUCTIONS."\n\n已通过检查的计划", $executing['instructions']);
        $this->assertStringEndsWith("1. lookup_course_purchase：确认购买记录和购买日期\n2. create_refund_request：提交退款申请\n3. reply：告诉用户结果", $executing['instructions']);
    }

    public function test_only_planned_tools_are_offered_and_others_are_refused(): void
    {
        $user = $this->buyer();
        // 计划里只有查询；执行时模型仍然请求了提交退款
        $this->fakeModel($this->planResponse(self::LOOKUP_ONLY_PLAN), $this->refund('call_1'), $this->text('我只能帮你确认购买记录。'));

        $run = app(AgentRunner::class)->startWithPlan($user, '我买过这门课吗？');
        app(AgentRunner::class)->advance($run);

        $this->assertSame(['lookup_course_purchase'], array_column(Http::recorded()[1][0]['tools'], 'name'));
        $this->assertSame(['error' => '这个工具不在计划里'], $this->toolOutputs(2)['call_1']);
        $this->assertSame(AgentRun::COMPLETED, $run->status);
        $this->assertNull($run->pending_call);
        $this->assertSame(0, RefundRequest::count());
    }

    public function test_a_plan_that_fails_the_check_starts_nothing(): void
    {
        $user = $this->buyer();
        $this->fakeModel($this->planResponse([self::REFUND_PLAN[1], self::REFUND_PLAN[2]]));

        try {
            app(AgentRunner::class)->startWithPlan($user, '直接给我退款');
            $this->fail('应当抛出异常');
        } catch (StructuredOutputException $e) {
            $this->assertSame('business', $e->reason);
            $this->assertSame(['第 1 步有副作用，之前必须先有查询'], $e->errors);
        }
        $this->assertSame(0, AgentRun::count());
    }

    public function test_unknown_planning_usage_stops_the_run_before_it_starts(): void
    {
        $this->fakeModel($this->planResponse(self::LOOKUP_ONLY_PLAN, null));

        $run = app(AgentRunner::class)->startWithPlan($this->buyer(), '我买过这门课吗？');

        $this->assertSame([AgentRun::STOPPED, 'cost_unknown'], [$run->status, $run->stop_reason]);
        Http::assertSentCount(1);
    }

    public function test_plan_option_over_http(): void
    {
        $user = $this->buyer();
        $this->fakeModel($this->planResponse(self::LOOKUP_ONLY_PLAN), $this->lookup(), $this->text('你在 2026-12-07 买过这门课。'));

        $this->actingAs($user)->postJson('/ai/agent/runs', ['message' => '我买过这门课吗？', 'plan' => true])
            ->assertStatus(202)
            ->assertJson(['status' => AgentRun::COMPLETED, 'plan' => self::LOOKUP_ONLY_PLAN,
                'steps' => ['plan', 'model', 'tool:lookup_course_purchase', 'model']]);
    }

    public function test_a_rejected_plan_over_http_is_a_422(): void
    {
        $this->fakeModel($this->planResponse([['tool' => 'lookup_course_purchase', 'purpose' => '查']]));

        $this->actingAs($this->buyer())->postJson('/ai/agent/runs', ['message' => '我买过这门课吗？', 'plan' => true])
            ->assertStatus(422)
            ->assertJson(['errors' => ['reply 必须是最后一步，且只出现一次']]);
        $this->assertSame(0, AgentRun::count());
    }

    public function test_runs_without_a_plan_are_unchanged(): void
    {
        $this->fakeModel($this->text('你好。'));

        $run = app(AgentRunner::class)->advance($this->startRun($this->buyer(), '你好'));

        $this->assertNull($run->plan);
        $this->assertSame(AgentRunner::INSTRUCTIONS, Http::recorded()[0][0]['instructions']);
        $this->assertCount(2, Http::recorded()[0][0]['tools']);
    }
}
