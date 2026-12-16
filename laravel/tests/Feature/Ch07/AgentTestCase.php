<?php

namespace Tests\Feature\Ch07;

use App\Agent\AgentRunner;
use App\Models\AgentRun;
use App\Models\CoursePurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class AgentTestCase extends TestCase
{
    use RefreshDatabase;

    protected const SLUG = 'ai-app-dev-guide-for-engineers';

    protected const USAGE = ['input_tokens' => 1000, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 100];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-10 12:00:00');
        config([
            'services.openai.key' => 'test-key',
            'services.openai.model' => 'test-model',
            'services.agent.max_steps' => 6,
            'services.agent.max_cost_usd' => 0.05,
            // 测试用的虚构单价，不是任何模型的报价
            'services.agent.price_per_million' => ['input' => 1.0, 'cached_input' => 0.1, 'output' => 4.0],
        ]);
    }

    protected function buyer(string $purchasedAt = '2026-12-07 09:00:00'): User
    {
        $user = User::factory()->create();
        CoursePurchase::create(['user_id' => $user->id, 'course_slug' => self::SLUG, 'purchased_at' => $purchasedAt]);

        return $user;
    }

    protected function text(string $value, ?array $usage = self::USAGE): array
    {
        return ['status' => 'completed', 'usage' => $usage,
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $value]]]]];
    }

    protected function toolCall(string $name, array $arguments, string $callId, ?array $usage = self::USAGE): array
    {
        return ['status' => 'completed', 'usage' => $usage, 'output' => [
            ['type' => 'reasoning', 'id' => 'rs_'.$callId, 'encrypted_content' => 'opaque'],
            ['type' => 'function_call', 'call_id' => $callId, 'name' => $name, 'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE)],
        ]];
    }

    protected function lookup(string $callId = 'call_1', string $slug = self::SLUG): array
    {
        return $this->toolCall('lookup_course_purchase', ['course_slug' => $slug], $callId);
    }

    protected function refund(string $callId = 'call_2', string $reason = '买重了'): array
    {
        return $this->toolCall('create_refund_request', ['course_slug' => self::SLUG, 'reason' => $reason], $callId);
    }

    protected function fakeModel(array ...$responses): void
    {
        $sequence = Http::sequence();
        foreach ($responses as $response) {
            $sequence->push($response);
        }
        // 序列用完后再请求会抛异常：循环多问了一次模型，测试就会失败
        Http::fake(['api.openai.com/v1/responses' => $sequence]);
    }

    protected function startRun(User $user, string $message = '我 3 天前买了这门课，买重了，想退款。'): AgentRun
    {
        return app(AgentRunner::class)->start($user, $message);
    }

    /** 取出某次请求里交还给模型的工具结果，按 call_id 索引。 */
    protected function toolOutputs(int $requestIndex): array
    {
        return collect(Http::recorded()[$requestIndex][0]['input'])->where('type', 'function_call_output')
            ->mapWithKeys(fn ($item) => [$item['call_id'] => json_decode($item['output'], true)])->all();
    }
}
