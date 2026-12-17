<?php

namespace Tests\Feature\Ch09;

use App\Ai\ModelGateway;
use App\Models\AiCall;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** 9-5 Observability：调用记录表。 */
class CallRecordTest extends GatewayTestCase
{
    private const PRICES = ['input' => 2.0, 'cached_input' => 0.5, 'output' => 8.0];

    public function test_one_row_per_task_with_usage_cost_and_check_result(): void
    {
        config(['services.ai.price_per_million' => self::PRICES]);
        Http::fake(['api.openai.com/*' => Http::response($this->completed('一句话。',
            ['input_tokens' => 1000, 'input_tokens_details' => ['cached_tokens' => 400], 'output_tokens' => 50]))]);

        app(ModelGateway::class)->run($this->task(['check' => fitsCard(...)]), $this->user->id);

        $call = AiCall::query()->sole();
        $this->assertSame(
            ['demo', 'ok', 'main-model', 'demo-v1', 1, 1000, 400, 50, true, 'resp_test'],
            [$call->task, $call->status, $call->model, $call->prompt_version, $call->attempts,
                $call->input_tokens, $call->cached_input_tokens, $call->output_tokens, $call->passed_check, $call->response_id],
        );
        // (1000 - 400) × 2 + 400 × 0.5 + 50 × 8 = 1800，除以一百万
        $this->assertEqualsWithDelta(0.0018, $call->cost_usd, 1e-12);
        $this->assertSame($this->user->id, $call->user_id);
    }

    public function test_cost_is_unknown_when_an_earlier_attempt_failed(): void
    {
        config(['services.ai.price_per_million' => self::PRICES]);
        Http::fake(['api.openai.com/*' => Http::sequence()->push([], 500)->push($this->completed('一句话。'))]);

        app(ModelGateway::class)->run($this->task(), $this->user->id);

        $call = AiCall::query()->sole();
        $this->assertSame([2, 100, null], [$call->attempts, $call->input_tokens, $call->cost_usd]);
    }

    public function test_cost_is_unknown_without_prices_or_usage(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed('一句话。'))]);
        app(ModelGateway::class)->run($this->task(), $this->user->id);
        $this->assertNull(AiCall::query()->sole()->cost_usd);
    }

    public function test_neither_the_table_nor_the_log_holds_input_or_output_text(): void
    {
        Log::spy();
        Http::fake(['api.openai.com/*' => Http::response($this->completed('一句话摘要。'))]);

        app(ModelGateway::class)->run($this->task(), $this->user->id);

        $row = json_encode(DB::table('ai_calls')->first(), JSON_UNESCAPED_UNICODE);
        Log::shouldHaveReceived('info')->once()->withArgs(function (string $message, array $context) use ($row): bool {
            $logged = json_encode($context, JSON_UNESCAPED_UNICODE);
            foreach (['订单支付后', '一句话摘要', '把材料概括'] as $text) {
                $this->assertStringNotContainsString($text, $row);
                $this->assertStringNotContainsString($text, $logged);
            }

            return $message === 'ai.call' && $context['input_hash'] === hash('sha256', '材料正文：订单支付后仍显示待支付。');
        });
    }
}
