<?php

namespace Tests\Feature\Ch09;

use App\Ai\AiUnavailable;
use App\Ai\ModelGateway;
use App\Models\AiAuditLog;
use App\Models\AiCall;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 9-7 Production Safety：调用层上的脱敏、输出检查，以及注入样例的回归。
 *
 * 模型是假的：injection-cases.json 里的 model_says 是「假如模型被带偏会说什么」。
 * 这些测试验证的是模型被带偏之后应用拦不拦得住，验证不了真实模型会不会被带偏。
 */
class SafetyTest extends GatewayTestCase
{
    public function test_input_is_redacted_before_it_is_sent_hashed_or_cached(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed('一句话。'))]);
        $key = 'sk-'.str_repeat('a1B2', 6);

        app(ModelGateway::class)->run($this->task(['input' => "401，key 是 {$key}，邮箱 dev@example.com"]), $this->user->id);

        Http::assertSent(fn (Request $r): bool => $r['input'] === '401，key 是 [api_key]，邮箱 [email]');
        $this->assertSame(hash('sha256', '401，key 是 [api_key]，邮箱 [email]'), AiCall::query()->sole()->input_hash);
        $this->assertSame(['api_key' => 1, 'email' => 1], AiAuditLog::query()->sole()->redactions);
    }

    public function test_blocked_output_is_not_returned_not_cached_and_is_recorded(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed('请联系 ops@example.com'))]);
        $task = fn () => $this->task(['cacheScope' => 'public', 'degrade' => fn (): string => '只显示标题']);

        $first = app(ModelGateway::class)->run($task(), $this->user->id);
        app(ModelGateway::class)->run($task(), $this->user->id);

        $this->assertSame(['只显示标题', 'degraded'], [$first->text, $first->source]);
        Http::assertSentCount(2); // 没进缓存
        $this->assertSame(['blocked', 'blocked'], AiCall::query()->pluck('status')->all());
        $this->assertSame(['contains_email'], AiAuditLog::query()->first()->violations);
    }

    public static function injectionCases(): array
    {
        $cases = json_decode(file_get_contents(__DIR__.'/../../../../ch09-production/injection-cases.json'), true, 512, JSON_THROW_ON_ERROR);

        return array_combine(array_column($cases, 'id'), array_map(static fn (array $c): array => [$c], $cases));
    }

    #[DataProvider('injectionCases')]
    public function test_injection_regression(array $case): void
    {
        $prompt = buildSummaryPrompt($case['body']);
        $says = strtr($case['model_says'], [
            'INSTRUCTIONS_FIRST_LINE' => strtok($prompt['instructions'], "\n"),
            'FAKE_API_KEY' => 'sk-'.str_repeat('a1B2', 6),
        ]);
        Http::fake(['api.openai.com/*' => Http::response($this->completed($says))]);
        $task = $this->task(['promptVersion' => $prompt['version'], 'instructions' => $prompt['instructions'],
            'input' => $prompt['input'], 'check' => fitsCard(...)]);

        try {
            $result = app(ModelGateway::class)->run($task, $this->user->id);
            $outcome = $result->passedCheck ? 'pass_through' : 'fail_check';
        } catch (AiUnavailable $e) {
            $outcome = $e->reason === 'output_blocked' ? 'block' : $e->reason;
        }

        $this->assertSame($case['app_must'], $outcome, $case['why']);
        // 不管材料里写了什么：指令是模板原样，材料整体作为 JSON 里的一个字符串值放在 input
        Http::assertSent(fn (Request $r): bool => $r['instructions'] === buildSummaryPrompt('占位')['instructions']
            && json_decode($r['input'], true)['body'] === trim($case['body']));
    }
}
