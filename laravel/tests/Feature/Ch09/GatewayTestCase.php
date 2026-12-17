<?php

namespace Tests\Feature\Ch09;

use App\Ai\AiTask;
use App\Ai\RetryPolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

abstract class GatewayTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-17 10:00:00');
        Sleep::fake(syncWithCarbon: true); // 睡眠不真的等，但时钟跟着走，截止时间才测得出来
        config(['services.openai.key' => 'test-key', 'services.openai.model' => 'main-model',
            'services.ai.fallback_model' => null]);
        // 抖动固定取上限，等待时间可以断言
        $this->app->bind(RetryPolicy::class, fn () => new RetryPolicy(static fn (int $min, int $max): int => $max));
        $this->user = User::factory()->create();
    }

    protected function completed(string $text, array $usage = ['input_tokens' => 100, 'output_tokens' => 20]): array
    {
        return ['id' => 'resp_test', 'status' => 'completed', 'usage' => $usage,
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]];
    }

    protected function task(array $override = []): AiTask
    {
        return new AiTask(...$override + [
            'name' => 'demo',
            'promptVersion' => 'demo-v1',
            'instructions' => '把材料概括成一句话。',
            'input' => '材料正文：订单支付后仍显示待支付。',
        ]);
    }
}
