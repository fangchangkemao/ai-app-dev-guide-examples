<?php

namespace Tests\Feature\Ch10;

use App\Capstone\SupportDesk;
use App\Console\Commands\KbIndex;
use App\Models\Order;
use App\Models\SupportTicket;
use App\Rag\KbIndexer;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeEmbeddings;

/** 10-6 AI 客服：知识库 + 订单 + 转人工。协调者和专员是 7-7 的类，这里测的是转人工的规则。 */
class SupportDeskTest extends CapstoneTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.rag.min_score' => 0.3]);
    }

    private function fakeDesk(array ...$responses): void
    {
        $sequence = Http::sequence();
        foreach ($responses as $response) {
            $sequence->push($response);
        }
        Http::fake(['api.openai.com/v1/embeddings' => FakeEmbeddings::response(), 'api.openai.com/v1/responses' => $sequence]);
    }

    private function indexDocs(): void
    {
        foreach (glob(base_path('../ch06-rag/docs/*.md')) as $file) {
            $doc = KbIndex::parse(file_get_contents($file));
            app(KbIndexer::class)->index(basename($file), $doc['title'], $doc['audience'], $doc['body']);
        }
    }

    private function delegate(string $specialist, string $question, string $id = 'd1'): array
    {
        return $this->toolCall('ask_'.$specialist, ['question' => $question], $id);
    }

    private function ask(string $question)
    {
        return $this->actingAs($this->user)->postJson('/ai/desk/ask', ['question' => $question]);
    }

    public function test_knowledge_base_question_is_answered_from_retrieved_passages(): void
    {
        $this->fakeDesk(
            $this->delegate('kb', '购买后多少天内可以申请退款'),
            $this->toolCall('search_knowledge_base', ['query' => '购买后多少天内可以申请退款']),
            $this->text('7 天内可以申请（课程常见问题 > 退款）。'),
            $this->text('购买后 7 天内可以申请退款。'),
        );
        $this->indexDocs(); // 入库只用到假的 Embeddings 接口，不消耗上面排好的模型响应

        $this->ask('买了之后几天内能退款？')->assertOk()->assertExactJson(
            ['text' => '购买后 7 天内可以申请退款。', 'handoff' => false, 'ticket_id' => null, 'grounded' => true]);
        $this->assertSame(0, SupportTicket::query()->count());
    }

    public function test_order_question_goes_to_the_order_specialist(): void
    {
        Order::query()->create(['user_id' => $this->user->id, 'order_no' => 'EX20261201', 'item' => '机械键盘', 'status' => 'paid', 'paid_at' => '2026-12-10 09:00:00']);
        $this->fakeDesk(
            $this->delegate('orders', '订单 EX20261201 的状态'),
            $this->toolCall('lookup_order_status', ['order_no' => 'EX20261201']),
            $this->text('已付款，尚未发货。'),
            $this->text('订单 EX20261201 已付款，还没有发货。'),
        );

        $this->ask('我的订单 EX20261201 到哪了')->assertOk()->assertJsonPath('handoff', false)->assertJsonPath('grounded', true);
        // 专员拿到的工具只有自己那一个
        $this->assertSame(['lookup_order_status'], array_column($this->modelRequest(1)['tools'], 'name'));
    }

    public function test_nothing_in_the_knowledge_base_hands_off_instead_of_showing_the_models_answer(): void
    {
        $this->fakeDesk(
            $this->delegate('kb', '企业团购折扣'),
            $this->toolCall('search_knowledge_base', ['query' => 'zzzz qqqq xxxx']),
            $this->text('知识库里没有相关资料。'),
            $this->text('企业团购一般可以打八折。'), // 协调者硬答
        );
        $this->indexDocs();

        $response = $this->ask('企业团购有折扣吗？')->assertOk()->assertJsonPath('handoff', true)->assertJsonPath('grounded', false);

        $ticket = SupportTicket::query()->sole();
        $this->assertSame(sprintf(SupportDesk::HANDOFF_TEXT, $ticket->id), $response->json('text'));
        $this->assertStringNotContainsString('八折', $response->getContent());
        $this->assertSame([$this->user->id, 'open', 'handoff', '企业团购有折扣吗？'], [$ticket->user_id, $ticket->status, $ticket->source, $ticket->body]);
        $this->assertSame(['error' => '知识库里没有找到相关资料'], $this->toolOutputs(2)['call_1']);
    }

    public function test_coordinator_that_runs_out_of_budget_hands_off(): void
    {
        config(['services.agent.team_max_model_calls' => 1]);
        $this->fakeDesk($this->delegate('orders', '订单状态'));

        $this->ask('订单到哪了')->assertOk()->assertJsonPath('handoff', true);
        $this->assertSame('handoff', SupportTicket::query()->sole()->source);
    }

    public function test_upstream_failure_hands_off(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([], 500)]);

        $this->ask('订单到哪了')->assertOk()->assertJsonPath('handoff', true)->assertJsonPath('ticket_id', SupportTicket::query()->sole()->id);
    }

    public function test_reply_without_any_lookup_is_marked_as_not_grounded(): void
    {
        $this->fakeDesk($this->text('你好，有什么可以帮你？'));

        $this->ask('你好')->assertOk()->assertExactJson(['text' => '你好，有什么可以帮你？', 'handoff' => false, 'ticket_id' => null, 'grounded' => false]);
    }
}
