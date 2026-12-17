<?php

namespace Tests\Feature\Ch10;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class CapstoneTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-17 10:00:00');
        config(['services.openai.key' => 'test-key', 'services.openai.model' => 'test-model',
            'services.openai.embedding_model' => 'test-embedding', 'services.ai.fallback_model' => null]);
        $this->user = User::factory()->create();
    }

    protected function text(string $text): array
    {
        return ['id' => 'resp_test', 'status' => 'completed', 'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]];
    }

    protected function jsonText(array $value): array
    {
        return $this->text(json_encode($value, JSON_UNESCAPED_UNICODE));
    }

    protected function toolCall(string $name, array $arguments, string $callId = 'call_1'): array
    {
        return ['status' => 'completed', 'usage' => ['input_tokens' => 100, 'output_tokens' => 20], 'output' => [
            ['type' => 'function_call', 'call_id' => $callId, 'name' => $name, 'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE)],
        ]];
    }

    /** Responses 接口按顺序返回这些响应；用完后再请求会抛异常。 */
    protected function fakeModel(array ...$responses): void
    {
        $sequence = Http::sequence();
        foreach ($responses as $response) {
            $sequence->push($response);
        }
        Http::fake(['api.openai.com/v1/responses' => $sequence]);
    }

    /** 第 $index 次发给 Responses 接口的请求。 */
    protected function modelRequest(int $index = 0): \Illuminate\Http\Client\Request
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn ($request) => str_contains($request->url(), '/v1/responses'))->values()[$index];
    }

    /** 某次请求里交还给模型的工具结果，按 call_id 索引。 */
    protected function toolOutputs(int $index): array
    {
        return collect($this->modelRequest($index)['input'])->where('type', 'function_call_output')
            ->mapWithKeys(fn ($item) => [$item['call_id'] => json_decode($item['output'], true)])->all();
    }
}
