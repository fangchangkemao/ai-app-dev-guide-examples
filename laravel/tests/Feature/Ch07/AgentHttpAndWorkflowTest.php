<?php

namespace Tests\Feature\Ch07;

use App\Models\AgentRun;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\RefundWorkflow;
use Illuminate\Support\Facades\Http;

/** 第 7 章 AI Agent：HTTP 接口，以及固定流程与 Agent 的同题对照。 */
class AgentHttpAndWorkflowTest extends AgentTestCase
{
    private const MESSAGE = '我 3 天前买了 '.self::SLUG.'，买重了，想退款。';

    private function intent(?string $slug, ?string $reason): array
    {
        return $this->text(json_encode(['course_slug' => $slug, 'reason' => $reason], JSON_UNESCAPED_UNICODE));
    }

    public function test_start_wait_confirm_finish_over_http(): void
    {
        $user = $this->buyer();
        $this->fakeModel($this->lookup(), $this->refund(), $this->text('退款申请已提交，等待审核。'));

        // 测试里队列是同步的：发起后任务立刻执行到需要确认的地方
        $started = $this->actingAs($user)->postJson('/ai/agent/runs', ['message' => self::MESSAGE])->assertStatus(202);
        $started->assertJson(['status' => AgentRun::WAITING, 'answer' => null,
            'pending' => ['tool' => 'create_refund_request', 'summary' => '为课程 '.self::SLUG.' 提交退款申请，原因：买重了']]);
        $id = $started->json('id');
        $this->assertSame(0, RefundRequest::count());

        $this->postJson("/ai/agent/runs/{$id}/confirm", ['approve' => true])->assertOk()
            ->assertJson(['status' => AgentRun::COMPLETED, 'answer' => '退款申请已提交，等待审核。', 'pending' => null]);
        $this->assertSame(1, RefundRequest::count());

        $this->getJson("/ai/agent/runs/{$id}")->assertOk()->assertJsonPath('steps', [
            'model', 'tool:lookup_course_purchase', 'model', 'wait:create_refund_request', 'confirm:approved', 'model']);
        // 已经结束的运行不能再确认
        $this->postJson("/ai/agent/runs/{$id}/confirm", ['approve' => true])->assertStatus(409);
    }

    public function test_only_the_owner_can_see_or_confirm_a_run(): void
    {
        $this->fakeModel($this->refund('call_1'));
        $id = $this->actingAs($this->buyer())->postJson('/ai/agent/runs', ['message' => self::MESSAGE])->json('id');

        $other = User::factory()->create();
        $this->actingAs($other)->getJson("/ai/agent/runs/{$id}")->assertNotFound();
        $this->actingAs($other)->postJson("/ai/agent/runs/{$id}/confirm", ['approve' => true])->assertNotFound();
        $this->assertSame(0, RefundRequest::count());
    }

    public function test_guest_is_rejected(): void
    {
        Http::fake();

        $this->postJson('/ai/agent/runs', ['message' => self::MESSAGE])->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_workflow_and_agent_reach_the_same_proposal_for_the_same_request(): void
    {
        $user = $this->buyer();

        // 固定流程：一次模型调用，只用来取出课程和原因
        $this->fakeModel($this->intent(self::SLUG, '买重了'));
        $workflow = app(RefundWorkflow::class)->handle(self::MESSAGE, $user);
        Http::assertSentCount(1);
        $this->assertSame('needs_confirmation', $workflow['status']);

        // Agent：模型自己决定先查再提交，两次模型调用后走到同一个待确认的操作
        $run = $this->startRun($user, self::MESSAGE);
        $this->fakeAgent($this->lookup(), $this->refund());
        $run = app(\App\Agent\AgentRunner::class)->advance($run);

        $this->assertSame(2, $run->model_calls);
        $this->assertSame($workflow['proposal']['arguments'], json_decode($run->pending_call['arguments'], true));
        $this->assertSame($workflow['proposal']['summary'], $run->pending_call['summary']);
        // 两边都还没有写入
        $this->assertSame(0, RefundRequest::count());
    }

    public function test_workflow_declines_by_rule_without_a_second_model_call(): void
    {
        $this->fakeModel($this->intent(self::SLUG, '不想学了'));

        $result = app(RefundWorkflow::class)->handle('想退款', $this->buyer('2026-11-10 09:00:00'));

        $this->assertSame(['status' => 'declined', 'text' => '购买已超过 7 天，不能申请退款', 'proposal' => null], $result);
        Http::assertSentCount(1);
    }

    public function test_workflow_asks_for_more_when_the_course_is_missing(): void
    {
        $this->fakeModel($this->intent(null, '买重了'));

        $this->assertSame('need_more_info', app(RefundWorkflow::class)->handle('我想退款', $this->buyer())['status']);
    }

    public function test_workflow_executes_only_after_confirmation(): void
    {
        $user = $this->buyer();
        $this->fakeModel($this->intent(self::SLUG, '买重了'));
        $workflow = app(RefundWorkflow::class);
        $proposal = $workflow->handle(self::MESSAGE, $user)['proposal'];
        $this->assertSame(0, RefundRequest::count());

        $this->assertSame('pending_review', $workflow->execute($proposal['arguments'], $user)['status']);
        $this->assertSame(1, RefundRequest::count());
    }

    /** 同一个测试里第二次装假响应：换掉前一个序列。 */
    private function fakeAgent(array ...$responses): void
    {
        $queue = $responses;
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/responses' => function () use (&$queue) {
            return Http::response(array_shift($queue) ?? throw new \OutOfBoundsException('响应用完了'));
        }]);
    }
}
