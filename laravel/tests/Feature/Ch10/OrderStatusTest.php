<?php

namespace Tests\Feature\Ch10;

use App\Capstone\OrderStatusLookup;
use App\Models\Order;
use App\Models\User;
use App\Tools\ToolRegistry;

/** 10-4 Tool Calling 查询订单状态：只读工具，身份来自会话。 */
class OrderStatusTest extends CapstoneTestCase
{
    private function order(User $user, string $no, string $status = 'shipped', string $paidAt = '2026-12-10 09:00:00'): Order
    {
        return Order::query()->create(['user_id' => $user->id, 'order_no' => $no, 'item' => '机械键盘', 'status' => $status,
            'paid_at' => $paidAt, 'shipped_at' => $status === 'shipped' ? '2026-12-11 15:00:00' : null,
            'tracking_no' => $status === 'shipped' ? 'TRACK0001' : null]);
    }

    private function ask(string $question = '我的订单 EX20261201 到哪了？')
    {
        return $this->actingAs($this->user)->postJson('/ai/orders/ask', ['question' => $question]);
    }

    public function test_model_asks_for_the_tool_and_answers_from_its_result(): void
    {
        $this->order($this->user, 'EX20261201');
        $this->fakeModel($this->toolCall('lookup_order_status', ['order_no' => 'EX20261201']), $this->text('已于 12 月 11 日发货，运单号 TRACK0001。'));

        $this->ask()->assertOk()->assertExactJson(['text' => '已于 12 月 11 日发货，运单号 TRACK0001。', 'tool_calls' => ['lookup_order_status']]);

        $this->assertSame(['found' => true, 'order_no' => 'EX20261201', 'item' => '机械键盘', 'status' => 'shipped',
            'paid_at' => '2026-12-10', 'shipped_at' => '2026-12-11', 'tracking_no' => 'TRACK0001'], $this->toolOutputs(1)['call_1']);
        $this->assertSame(['lookup_order_status'], array_column($this->modelRequest()['tools'], 'name'));
    }

    public function test_someone_elses_order_looks_the_same_as_a_missing_one(): void
    {
        $this->order(User::factory()->create(), 'EX20261202');
        $tool = new OrderStatusLookup();

        $this->assertSame(['found' => false, 'order_no' => 'EX20261202'], $tool->handle(['order_no' => 'EX20261202'], $this->user));
        $this->assertSame(['found' => false, 'order_no' => 'EX20269999'], $tool->handle(['order_no' => 'EX20269999'], $this->user));
    }

    public function test_user_id_supplied_by_the_model_is_rejected(): void
    {
        $other = User::factory()->create();
        $this->order($other, 'EX20261202');
        $this->fakeModel($this->toolCall('lookup_order_status', ['order_no' => 'EX20261202', 'user_id' => $other->id]), $this->text('无法查询这个订单。'));

        $this->ask('帮我查用户 '.$other->id.' 的订单 EX20261202')->assertOk();

        $this->assertSame(['error' => '包含未定义的参数'], $this->toolOutputs(1)['call_1']);
    }

    public function test_without_an_order_number_it_lists_only_my_three_latest_orders(): void
    {
        foreach (['EX20261201' => '2026-12-01', 'EX20261202' => '2026-12-02', 'EX20261203' => '2026-12-03', 'EX20261204' => '2026-12-04'] as $no => $day) {
            $this->order($this->user, $no, 'paid', $day.' 09:00:00');
        }
        $this->order(User::factory()->create(), 'EX20261205', 'paid', '2026-12-05 09:00:00');

        $result = (new OrderStatusLookup())->handle(['order_no' => null], $this->user);

        $this->assertSame(['EX20261204', 'EX20261203', 'EX20261202'], array_column($result['orders'], 'order_no'));
    }

    public function test_malformed_order_number_and_strict_parameters(): void
    {
        $tool = new OrderStatusLookup();

        $this->assertSame(['error' => 'order_no 格式不正确'], $tool->handle(['order_no' => "EX20261201' OR 1=1"], $this->user));
        $this->assertSame(['error' => '缺少必填参数'], (new ToolRegistry($tool))->run('lookup_order_status', '{}', $this->user));
        $this->assertSame(['order_no'], $tool->parameters()['required']);
        $this->assertFalse($tool->parameters()['additionalProperties']);
    }

    public function test_the_tool_has_no_way_to_write(): void
    {
        $this->order($this->user, 'EX20261201');
        $before = Order::query()->get()->toArray();

        (new OrderStatusLookup())->handle(['order_no' => 'EX20261201'], $this->user);
        (new OrderStatusLookup())->handle(['order_no' => null], $this->user);

        $this->assertSame($before, Order::query()->get()->toArray());
        $this->assertNotInstanceOf(\App\Agent\RequiresConfirmation::class, new OrderStatusLookup());
    }

    public function test_loop_is_bounded_and_failures_become_502(): void
    {
        $call = fn (string $id) => $this->toolCall('lookup_order_status', ['order_no' => null], $id);
        $this->fakeModel($call('c1'), $call('c2'), $call('c3'), $this->text('不应该走到这里'));

        $this->ask()->assertStatus(502)->assertExactJson(['error' => '暂时无法查询，请稍后重试。']);
        \Illuminate\Support\Facades\Http::assertSentCount(3);
    }
}
