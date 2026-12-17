<?php

namespace Tests\Feature\Ch10;

use App\Agent\AgentRunner;
use App\Jobs\AdvanceAfterSalesRun;
use App\Models\AgentMemory;
use App\Models\AgentRun;
use App\Models\CoursePurchase;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 10-9 AI Agent 实战：售后 Agent。循环是第 7 章的 AgentRunner，这里测的是换了工具清单之后的装配，
 * 以及 ch10-capstone/trajectories/*.json 的回放（模型的每一步是固定的）。
 */
class AfterSalesAgentTest extends CapstoneTestCase
{
    private const PRICES = ['input' => 1.0, 'cached_input' => 0.1, 'output' => 4.0]; // 测试用的虚构单价

    public static function trajectories(): array
    {
        $cases = [];
        foreach (glob(dirname(__DIR__, 4).'/ch10-capstone/trajectories/*.json') as $file) {
            $cases[basename($file, '.json')] = [$file];
        }

        return $cases;
    }

    #[DataProvider('trajectories')]
    public function test_replay(string $file): void
    {
        $t = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        Carbon::setTestNow($t['today'].' 12:00:00');
        config(['services.agent.max_steps' => $t['limits']['max_steps'], 'services.agent.max_cost_usd' => $t['limits']['max_cost_usd'],
            'services.agent.price_per_million' => $t['price_per_million']]);
        $user = User::query()->findOrFail($t['user_id']); // setUp 里建的第一个用户
        foreach ($t['orders'] as $order) {
            Order::query()->create($order);
        }
        foreach ($t['purchases'] as $purchase) {
            CoursePurchase::create($purchase);
        }
        $this->fakeModel(...$t['responses']);
        /** @var AgentRunner $runner */
        $runner = app('capstone.agent');

        $run = $runner->advance($runner->startWithPlan($user, $t['message']));
        foreach ($t['confirmations'] as $approved) {
            $this->assertSame(AgentRun::WAITING, $run->status, '轨迹里有确认，但运行没有在等待');
            $runner->advance($runner->confirm($run, $approved));
        }

        $this->assertSame($t['expect'], [
            'status' => $run->status,
            'stop_reason' => $run->stop_reason,
            'model_calls' => $run->model_calls,
            'tickets' => SupportTicket::query()->count(),
            'refund_requests' => RefundRequest::query()->count(),
            'memories' => AgentMemory::query()->count(),
            'answer' => $run->answer,
            'events' => $run->events(),
        ]);
        Http::assertSentCount(count($t['responses'])); // 录好的响应正好用完
    }

    public function test_agent_has_five_tools_and_the_two_that_write_need_confirmation(): void
    {
        config(['services.agent.price_per_million' => self::PRICES]);
        $plan = ['steps' => [['tool' => 'lookup_order_status', 'purpose' => '查订单'], ['tool' => 'reply', 'purpose' => '回复']]];
        $this->fakeModel($this->jsonText($plan), $this->jsonText(['steps' => [['tool' => 'reply', 'purpose' => '回复']]]));

        app('capstone.agent')->startWithPlan($this->user, '订单到哪了');

        $this->assertSame(['lookup_course_purchase', 'create_refund_request', 'lookup_order_status', 'create_support_ticket', 'remember_preference', 'reply'],
            $this->modelRequest()['text']['format']['schema']['properties']['steps']['items']['properties']['tool']['enum']);
        // 第 7 章自己的 Agent 没有变：还是两个工具
        app(AgentRunner::class)->startWithPlan($this->user, '你好');
        $this->assertSame(['lookup_course_purchase', 'create_refund_request', 'reply'],
            $this->modelRequest(1)['text']['format']['schema']['properties']['steps']['items']['properties']['tool']['enum']);
    }

    public function test_http_flow_with_confirmation_and_trace(): void
    {
        config(['services.agent.price_per_million' => self::PRICES]);
        $t = json_decode(file_get_contents(dirname(__DIR__, 4).'/ch10-capstone/trajectories/ticket-approved.json'), true);
        Order::query()->create($t['orders'][0]);
        $this->fakeModel(...$t['responses']);

        $id = $this->actingAs($this->user)->postJson('/ai/after-sales/runs', ['message' => $t['message']])
            ->assertStatus(202)->assertJsonPath('status', 'waiting_confirmation')->assertJsonPath('pending.tool', 'create_support_ticket')
            ->assertJsonPath('plan.1.tool', 'create_support_ticket')->json('id');
        $this->assertSame(0, SupportTicket::query()->count()); // 确认之前没有建工单

        $this->actingAs($this->user)->postJson("/ai/after-sales/runs/{$id}/confirm", ['approve' => true])
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('usage.model_calls', 4);
        $this->assertSame(['open', 'agent'], array_values(SupportTicket::query()->sole()->only(['status', 'source'])));

        $trace = $this->actingAs($this->user)->getJson("/ai/after-sales/runs/{$id}")->assertOk()->json('trace');
        $this->assertSame(['plan', 'model', 'tool', 'model', 'wait', 'confirm', 'model'], array_column($trace, 'type'));
        $this->assertStringNotContainsString('还没收到', json_encode($trace, JSON_UNESCAPED_UNICODE)); // 轨迹里没有对话原文
    }

    public function test_limits_from_chapter_7_still_stop_the_run(): void
    {
        config(['services.agent.price_per_million' => self::PRICES, 'services.agent.max_steps' => 2]);
        $plan = ['steps' => [['tool' => 'lookup_order_status', 'purpose' => '查订单'], ['tool' => 'reply', 'purpose' => '回复']]];
        $this->fakeModel($this->jsonText($plan), $this->toolCall('lookup_order_status', ['order_no' => null]));

        $this->actingAs($this->user)->postJson('/ai/after-sales/runs', ['message' => '订单到哪了'])
            ->assertStatus(202)->assertJsonPath('status', 'stopped')->assertJsonPath('stop_reason', 'max_steps');
    }

    public function test_runs_are_private_and_separate_from_the_chapter_7_endpoints(): void
    {
        config(['services.agent.price_per_million' => self::PRICES]);
        Queue::fake();
        $this->fakeModel($this->jsonText(['steps' => [['tool' => 'reply', 'purpose' => '回复']]]));
        $id = $this->actingAs($this->user)->postJson('/ai/after-sales/runs', ['message' => '你好'])->assertStatus(202)->json('id');
        Queue::assertPushed(AdvanceAfterSalesRun::class);

        $this->actingAs(User::factory()->create())->getJson("/ai/after-sales/runs/{$id}")->assertNotFound();
        // 第 7 章接口发起的运行，在这里查不到
        $other = app(AgentRunner::class)->start($this->user, '退款');
        $this->actingAs($this->user)->getJson("/ai/after-sales/runs/{$other->id}")->assertNotFound();
    }

    public function test_plan_that_fails_the_check_starts_nothing(): void
    {
        config(['services.agent.price_per_million' => self::PRICES]);
        $this->fakeModel($this->jsonText(['steps' => [['tool' => 'delete_account', 'purpose' => '删号']]]));

        $this->actingAs($this->user)->postJson('/ai/after-sales/runs', ['message' => '帮我删号'])->assertStatus(422);
        $this->assertSame(0, AgentRun::query()->count());
    }
}
