<?php

namespace Tests\Feature\Ch07;

use App\Agent\Team\Coordinator;
use App\Agent\Team\Specialist;
use App\Console\Commands\KbIndex;
use App\Models\User;
use App\Rag\KbIndexer;
use App\Services\OpenAiResponses;
use App\Tools\CoursePurchaseLookup;
use App\Tools\CreateRefundRequest;
use App\Tools\ToolRegistry;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\Support\FakeEmbeddings;

/** 7-7 多智能体协作：协调者把问题分给只读专员，再汇总。 */
class TeamTest extends AgentTestCase
{
    private const QUESTION = '我买过这门课吗？买了之后几天内能退款？';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.embedding_model' => 'test-embedding', 'services.rag.min_score' => 0.0]);
    }

    /** Embeddings 用假向量；Responses 按顺序返回录好的响应，用完后再请求会抛异常。 */
    private function fakeTeam(array ...$responses): void
    {
        $sequence = Http::sequence();
        foreach ($responses as $response) {
            $sequence->push($response);
        }
        Http::fake(['api.openai.com/v1/embeddings' => FakeEmbeddings::response(), 'api.openai.com/v1/responses' => $sequence]);
    }

    private function indexSampleDocs(): void
    {
        foreach (glob(base_path('../ch06-rag/docs/*.md')) as $file) {
            $doc = KbIndex::parse(file_get_contents($file));
            app(KbIndexer::class)->index(basename($file), $doc['title'], $doc['audience'], $doc['body']);
        }
    }

    private function ask(string $specialist, string $question, string $callId): array
    {
        return ['type' => 'function_call', 'call_id' => $callId, 'name' => 'ask_'.$specialist,
            'arguments' => json_encode(['question' => $question], JSON_UNESCAPED_UNICODE)];
    }

    private function calls(array ...$calls): array
    {
        return ['status' => 'completed', 'output' => $calls];
    }

    /** 只取发给 Responses 接口的请求，按先后。 */
    private function modelRequests(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn ($request) => str_contains($request->url(), '/v1/responses'))->values()->all();
    }

    public function test_coordinator_delegates_to_specialists_and_combines_their_answers(): void
    {
        $user = $this->buyer();
        $this->fakeTeam(
            // 协调者：一次问两个专员
            $this->calls($this->ask('orders', '当前用户是否购买了 '.self::SLUG.'？', 'd1'), $this->ask('kb', '购买后多少天内可以申请退款？', 'd2')),
            // 购买记录专员：查询 → 回答
            $this->lookup('o1'),
            $this->text('已购买，购买日期 2026-12-07。'),
            // 知识库专员：检索 → 回答
            $this->toolCall('search_knowledge_base', ['query' => '购买后多少天内可以申请退款'], 'k1'),
            $this->text('购买后 7 天内可以申请退款（course-faq.md，退款一节）。'),
            // 协调者：汇总
            $this->text('你在 2026-12-07 买过这门课；购买后 7 天内可以申请退款。'),
        );
        $this->indexSampleDocs();

        $result = app(Coordinator::class)->answer(self::QUESTION, $user);

        $this->assertSame(['completed', null, '你在 2026-12-07 买过这门课；购买后 7 天内可以申请退款。', 6],
            [$result['status'], $result['stop_reason'], $result['text'], $result['model_calls']]);
        $this->assertSame([
            'coordinator:model', 'coordinator:delegate:orders', 'orders:model', 'orders:tool:lookup_course_purchase', 'orders:model',
            'coordinator:delegate:kb', 'kb:model', 'kb:tool:search_knowledge_base', 'kb:model', 'coordinator:model',
        ], array_map(fn ($t) => $t['agent'].':'.$t['type'].(isset($t['name']) ? ':'.$t['name'] : ''), $result['trace']));

        $requests = $this->modelRequests();
        // 协调者手里只有「问专员」这两个工具
        $this->assertSame(Coordinator::INSTRUCTIONS, $requests[0]['instructions']);
        $this->assertSame(['ask_orders', 'ask_kb'], array_column($requests[0]['tools'], 'name'));
        // 专员只看得到协调者写给它的问题，看不到用户的原话；工具只有自己那一个
        $this->assertSame([['role' => 'user', 'content' => '当前用户是否购买了 '.self::SLUG.'？']], $requests[1]['input']);
        $this->assertSame(['lookup_course_purchase'], array_column($requests[1]['tools'], 'name'));
        $this->assertSame(['search_knowledge_base'], array_column($requests[3]['tools'], 'name'));
        // 知识库专员拿到的是第 6 章检索出的片段
        $passages = json_decode(collect($requests[4]['input'])->firstWhere('type', 'function_call_output')['output'], true)['passages'];
        $this->assertSame('课程常见问题 > 退款', $passages[0]['heading']);
        // 协调者最后一次请求里，两个专员的回答各对上各的 call_id
        $outputs = collect($requests[5]['input'])->where('type', 'function_call_output')->pluck('output', 'call_id');
        $this->assertSame(['answer' => '已购买，购买日期 2026-12-07。'], json_decode($outputs['d1'], true));
        $this->assertSame(['answer' => '购买后 7 天内可以申请退款（course-faq.md，退款一节）。'], json_decode($outputs['d2'], true));
    }

    public function test_permissions_follow_the_session_through_both_layers(): void
    {
        $member = User::factory()->create();
        $this->fakeTeam(
            $this->calls($this->ask('kb', '版主审核退款申请时核对什么', 'd1')),
            $this->toolCall('search_knowledge_base', ['query' => '版主审核退款申请时核对什么'], 'k1'),
            $this->text('知识库里没有这方面的公开说明。'),
            $this->text('这部分内容没有公开说明。'),
        );
        $this->indexSampleDocs();

        app(Coordinator::class)->answer('版主审核退款申请时核对什么？', $member);

        // 仅版主可见的文档没有进入任何一次发给模型的请求
        foreach ($this->modelRequests() as $request) {
            $sent = json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->assertStringNotContainsString('moderator-handbook.md', $sent);
            $this->assertStringNotContainsString('版主手册', $sent);
        }
    }

    public function test_all_agents_share_one_model_call_budget(): void
    {
        config(['services.agent.team_max_model_calls' => 2]);
        // 只准备了 2 个响应：第 3 次请求模型会让测试失败
        $this->fakeTeam($this->calls($this->ask('orders', '查一下购买记录', 'd1')), $this->lookup('o1'));

        $result = app(Coordinator::class)->answer(self::QUESTION, $this->buyer());

        $this->assertSame(['stopped', 'max_model_calls', null, 2],
            [$result['status'], $result['stop_reason'], $result['text'], $result['model_calls']]);
        $this->assertCount(2, $this->modelRequests());
    }

    public function test_a_specialist_that_keeps_calling_tools_is_cut_off(): void
    {
        $this->fakeTeam(
            $this->calls($this->ask('orders', '查一下购买记录', 'd1')),
            $this->lookup('o1', 'course-a'), $this->lookup('o2', 'course-b'), $this->lookup('o3', 'course-c'),
            $this->text('暂时查不到购买记录。'),
        );

        $result = app(Coordinator::class)->answer(self::QUESTION, $this->buyer());

        $this->assertSame('completed', $result['status']);
        $outputs = collect($this->modelRequests()[4]['input'])->where('type', 'function_call_output')->pluck('output', 'call_id');
        $this->assertSame(['error' => '专员的工具调用轮数超过上限'], json_decode($outputs['d1'], true));
    }

    public function test_bad_delegations_are_answered_with_an_error_and_reach_no_specialist(): void
    {
        $this->fakeTeam(
            $this->calls(
                $this->ask('billing', '开发票', 'd1'),
                ['type' => 'function_call', 'call_id' => 'd2', 'name' => 'ask_orders', 'arguments' => '{"question":"查订单","user_id":1}'],
                ['type' => 'function_call', 'call_id' => 'd3', 'name' => 'ask_orders', 'arguments' => '{"question":"  "}'],
            ),
            $this->text('暂时没法处理这个请求。'),
        );

        $result = app(Coordinator::class)->answer(self::QUESTION, $this->buyer());

        $this->assertSame(2, $result['model_calls']); // 没有任何专员被叫起来
        $outputs = collect($this->modelRequests()[1]['input'])->where('type', 'function_call_output')
            ->mapWithKeys(fn ($item) => [$item['call_id'] => json_decode($item['output'], true)]);
        $this->assertSame(['error' => '没有这个专员'], $outputs['d1']);
        $this->assertSame(['error' => '参数只能有 question，且不能为空或过长'], $outputs['d2']);
        $this->assertSame(['error' => '参数只能有 question，且不能为空或过长'], $outputs['d3']);
    }

    public function test_a_specialist_may_not_hold_a_tool_that_needs_confirmation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('create_refund_request');

        new Specialist('refunds', '处理退款', '处理退款。', new ToolRegistry(new CoursePurchaseLookup(), new CreateRefundRequest()), app(OpenAiResponses::class));
    }

    public function test_endpoint_returns_the_answer_and_the_steps(): void
    {
        $this->fakeTeam($this->text('你好，有什么可以帮你？'));

        $this->actingAs(User::factory()->create())->postJson('/ai/support/ask', ['question' => '你好'])
            ->assertOk()
            ->assertExactJson(['status' => 'completed', 'stop_reason' => null, 'text' => '你好，有什么可以帮你？',
                'model_calls' => 1, 'steps' => ['coordinator:model']]);
    }

    public function test_guest_is_rejected(): void
    {
        Http::fake();

        $this->postJson('/ai/support/ask', ['question' => '你好'])->assertUnauthorized();
        Http::assertNothingSent();
    }
}
