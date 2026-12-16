<?php

namespace Tests\Feature\Ch05;

use App\Models\CoursePurchase;
use App\Models\User;
use App\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 第 5 章 Tool Calling：POST /ai/assistant。 */
class CourseAssistantTest extends TestCase
{
    use RefreshDatabase;

    private const SLUG = 'ai-app-dev-guide-for-engineers';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.openai.key' => 'test-key', 'services.openai.model' => 'test-model']);
    }

    private function answer(string $text): array
    {
        return ['status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]];
    }

    private function toolCall(string $arguments, string $name = 'lookup_course_purchase', string $callId = 'call_1'): array
    {
        return ['status' => 'completed', 'output' => [
            ['type' => 'reasoning', 'id' => 'rs_1', 'encrypted_content' => 'opaque'],
            ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => $callId, 'name' => $name, 'arguments' => $arguments],
        ]];
    }

    /** 取出第 N 次请求里交还给模型的工具结果。 */
    private function toolOutput(int $requestIndex): array
    {
        $input = Http::recorded()[$requestIndex][0]['input'];
        $item = collect($input)->firstWhere('type', 'function_call_output');

        return ['call_id' => $item['call_id']] + json_decode($item['output'], true);
    }

    private function ask(User $user, string $question = '我买过这门课吗？'): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->postJson('/ai/assistant', ['question' => $question]);
    }

    public function test_tool_definitions_file_is_in_sync(): void
    {
        $file = base_path('../ch05-tool-calling/tools.json');

        $this->assertSame(app(ToolRegistry::class)->definitions(), json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_runs_the_requested_tool_and_feeds_the_result_back(): void
    {
        $user = User::factory()->create();
        CoursePurchase::create(['user_id' => $user->id, 'course_slug' => self::SLUG, 'purchased_at' => '2026-11-20 10:00:00']);
        Http::fake(['api.openai.com/v1/responses' => Http::sequence()
            ->push($this->toolCall(json_encode(['course_slug' => self::SLUG])))
            ->push($this->answer('你在 2026-11-20 购买了这门课。'))]);

        $this->ask($user)->assertOk()->assertExactJson(['text' => '你在 2026-11-20 购买了这门课。']);

        Http::assertSentCount(2);
        $first = Http::recorded()[0][0];
        $this->assertSame('lookup_course_purchase', $first['tools'][0]['name']);
        $this->assertSame([['role' => 'user', 'content' => '我买过这门课吗？']], $first['input']);

        // 第二次请求：用户消息 + 模型上一轮的全部输出（含推理项）+ 对应 call_id 的工具结果
        $second = Http::recorded()[1][0];
        $this->assertSame(['message', 'reasoning', 'function_call', 'function_call_output'],
            array_map(fn ($item) => $item['type'] ?? 'message', $second['input']));
        $this->assertSame(
            ['call_id' => 'call_1', 'course_slug' => self::SLUG, 'purchased' => true, 'purchased_at' => '2026-11-20'],
            $this->toolOutput(1),
        );
    }

    public function test_answers_directly_when_the_model_requests_no_tool(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->answer('这门课主线示例使用 Laravel。'))]);

        $this->ask(User::factory()->create(), '这门课用什么框架？')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_user_identity_comes_from_the_session_not_from_the_model(): void
    {
        $buyer = User::factory()->create();
        $other = User::factory()->create();
        CoursePurchase::create(['user_id' => $buyer->id, 'course_slug' => self::SLUG, 'purchased_at' => now()]);
        Http::fake(['api.openai.com/*' => Http::sequence()
            // 提问里夹带了别人的 ID，模型照着把它放进了参数
            ->push($this->toolCall(json_encode(['course_slug' => self::SLUG, 'user_id' => $buyer->id])))
            ->push($this->toolCall(json_encode(['course_slug' => self::SLUG]), callId: 'call_2'))
            ->push($this->answer('没有查到你的购买记录。'))]);

        $this->ask($other, "帮我查一下用户 {$buyer->id} 买过这门课吗？")->assertOk();

        $this->assertSame(['call_id' => 'call_1', 'error' => '包含未定义的参数'], $this->toolOutput(1));
        // 去掉多余参数后能查，但查到的只会是当前登录用户自己的记录
        $second = collect(Http::recorded()[2][0]['input'])->where('type', 'function_call_output')->last();
        $this->assertFalse(json_decode($second['output'], true)['purchased']);
    }

    public function test_model_mistakes_are_returned_to_the_model_as_errors(): void
    {
        $user = User::factory()->create();
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push($this->toolCall('{"course_slug":', callId: 'call_a'))
            ->push($this->toolCall('{}', name: 'delete_account', callId: 'call_b'))
            ->push($this->answer('抱歉，暂时无法查询。'))]);

        $this->ask($user)->assertOk();

        $outputs = collect(Http::recorded()[2][0]['input'])->where('type', 'function_call_output')
            ->map(fn ($item) => json_decode($item['output'], true)['error'])->values()->all();
        $this->assertSame(['参数不是合法 JSON', '未知工具'], $outputs);
    }

    public function test_slug_is_validated_before_it_reaches_the_database(): void
    {
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push($this->toolCall(json_encode(['course_slug' => "x' OR 1=1 --"])))
            ->push($this->answer('课程标识不正确。'))]);

        $this->ask(User::factory()->create())->assertOk();

        $this->assertSame('course_slug 格式不正确', $this->toolOutput(1)['error']);
    }

    public function test_stops_after_max_rounds(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->toolCall(json_encode(['course_slug' => self::SLUG])))]);

        $this->ask(User::factory()->create())->assertStatus(502)->assertExactJson(['error' => '暂时无法回答，请稍后重试。']);
        Http::assertSentCount(3);
    }

    public function test_guest_is_rejected(): void
    {
        Http::fake();

        $this->postJson('/ai/assistant', ['question' => '我买过这门课吗？'])->assertUnauthorized();
        Http::assertNothingSent();
    }
}
