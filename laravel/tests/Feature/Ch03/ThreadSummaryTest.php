<?php

namespace Tests\Feature\Ch03;

use App\Services\ThreadSummary;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/** 3-5「把模板接回应用」：两个入口共用模板，版本进日志，缓存键跟着材料变。 */
class ThreadSummaryTest extends TestCase
{
    private const BODY = '订单支付后仍显示待支付。';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.openai.key' => 'test-key', 'services.openai.model' => 'test-model']);
    }

    private function completed(string $text): array
    {
        return ['id' => 'resp_test', 'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]];
    }

    public function test_sends_template_instructions_and_json_material(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed("支付后仍显示待支付，修正回调地址后新订单正常，旧订单尚未处理。\n"))]);

        $text = app(ThreadSummary::class)->summarize(self::BODY, ['清缓存没用。', '改完回调地址，新订单正常，旧订单还没处理。']);

        $this->assertSame('支付后仍显示待支付，修正回调地址后新订单正常，旧订单尚未处理。', $text);
        Http::assertSent(function (Request $request): bool {
            $material = json_decode($request['input'], true);

            return str_contains($request['instructions'], '最多 60 个字符')
                && $material['body'] === self::BODY
                && count($material['updates']) === 2
                && $request['store'] === false;
        });
    }

    public function test_same_material_is_served_from_cache_but_a_new_update_is_not(): void
    {
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push($this->completed('支付后仍显示待支付。'))
            ->push($this->completed('支付后仍显示待支付，清缓存无效。'))]);
        $summary = app(ThreadSummary::class);

        $this->assertSame('支付后仍显示待支付。', $summary->summarize(self::BODY));
        $this->assertSame('支付后仍显示待支付。', $summary->summarize(self::BODY));
        Http::assertSentCount(1);

        // 楼主补充后材料变了：只用帖子 ID 做缓存键的话，这里会继续读到旧摘要
        $this->assertSame('支付后仍显示待支付，清缓存无效。', $summary->summarize(self::BODY, ['清缓存没用。']));
        Http::assertSentCount(2);
    }

    public function test_output_that_does_not_fit_the_card_falls_back_to_null(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed("摘要：第一行\n第二行"))]);

        $this->assertNull(app(ThreadSummary::class)->summarize(self::BODY));
    }

    public function test_blank_body_is_stopped_before_any_request(): void
    {
        Http::fake();

        try {
            app(ThreadSummary::class)->summarize("  \n");
            $this->fail('空白首帖应在调用模型前被拦住');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }
}
