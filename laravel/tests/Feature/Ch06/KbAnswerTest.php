<?php

namespace Tests\Feature\Ch06;

use App\Models\KbChunk;
use App\Models\User;
use App\Services\KbAnswerer;
use Illuminate\Support\Facades\Http;

/** 第 6 章 RAG：POST /ai/kb/answer。 */
class KbAnswerTest extends KbTestCase
{
    private const QUESTION = '购买后多少天内可以申请退款';

    private function modelSays(array|string $answer): array
    {
        $text = is_string($answer) ? $answer : json_encode($answer, JSON_UNESCAPED_UNICODE);

        return ['api.openai.com/v1/responses' => Http::response(['status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]])];
    }

    private function ask(?User $user = null, string $question = self::QUESTION): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user ?? User::factory()->create())->postJson('/ai/kb/answer', ['question' => $question]);
    }

    private function responsesRequest(): \Illuminate\Http\Client\Request
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->first(fn ($request) => str_contains($request->url(), '/v1/responses'));
    }

    public function test_answers_with_citations_that_point_back_to_the_source(): void
    {
        $this->fakeEmbeddings($this->modelSays(['answerable' => true, 'answer' => '购买后 7 天内可以申请退款 [1]。', 'citations' => [1]]));
        $this->indexSampleDocs();

        $this->ask()->assertOk()->assertExactJson([
            'answerable' => true,
            'text' => '购买后 7 天内可以申请退款 [1]。',
            'citations' => [['number' => 1, 'document' => 'course-faq.md', 'heading' => '课程常见问题 > 退款', 'start_line' => 10, 'end_line' => 12]],
        ]);

        $request = $this->responsesRequest();
        $this->assertSame(KbAnswerer::INSTRUCTIONS, $request['instructions']);
        $this->assertStringStartsWith("资料：\n[1] 课程常见问题 > 退款\n购买后 7 天内可以申请退款", $request['input']);
        $this->assertStringEndsWith("\n\n问题：".self::QUESTION, $request['input']);
        $this->assertSame('json_schema', $request['text']['format']['type']);
        $this->assertSame(KbAnswerer::schema(), $request['text']['format']['schema']);
        $this->assertFalse($request['store']);
    }

    public function test_moderator_only_material_is_never_sent_for_an_ordinary_member(): void
    {
        $answer = ['answerable' => false, 'answer' => '资料里没有提到。', 'citations' => []];
        $this->fakeEmbeddings($this->modelSays($answer));
        $this->indexSampleDocs();

        $this->ask(question: '版主审核退款申请时核对什么')->assertOk();
        $this->assertStringNotContainsString('审核备注', $this->responsesRequest()['input']);

        $this->ask(User::factory()->create(['is_moderator' => true]), '版主审核退款申请时核对什么')->assertOk();
        $last = collect(Http::recorded())->last()[0];
        $this->assertStringContainsString('审核备注只写事实', $last['input']);
    }

    public function test_an_answer_citing_a_number_that_was_not_supplied_is_rejected(): void
    {
        $this->fakeEmbeddings($this->modelSays(['answerable' => true, 'answer' => '30 天内都可以退 [7]。', 'citations' => [7]]));
        $this->indexSampleDocs();

        $this->ask()->assertStatus(502)->assertExactJson(['error' => '暂时无法回答，请稍后重试。']);
    }

    public function test_an_answer_without_any_citation_is_rejected(): void
    {
        $this->fakeEmbeddings($this->modelSays(['answerable' => true, 'answer' => '30 天内都可以退。', 'citations' => []]));
        $this->indexSampleDocs();

        $this->ask()->assertStatus(502);
    }

    public function test_output_that_is_not_the_agreed_json_is_rejected(): void
    {
        $this->fakeEmbeddings($this->modelSays('购买后 7 天内可以申请退款。'));
        $this->indexSampleDocs();

        $this->ask()->assertStatus(502);
    }

    public function test_the_model_is_not_called_when_nothing_was_retrieved(): void
    {
        $this->fakeEmbeddings(); // 知识库是空的

        $this->ask()->assertOk()->assertExactJson(['answerable' => false, 'text' => KbAnswerer::NO_MATERIAL, 'citations' => []]);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/v1/responses'));
    }

    public function test_material_is_trimmed_to_the_context_budget(): void
    {
        $this->fakeEmbeddings($this->modelSays(['answerable' => true, 'answer' => '7 天内 [1]。', 'citations' => [1]]));
        $this->indexSampleDocs();
        $first = "[1] 课程常见问题 > 退款\n".KbChunk::query()->where('heading', '课程常见问题 > 退款')->value('content');
        // 预算 = 固定部分 + 刚好够装第一片；按字节数上界计数
        config(['services.rag.context_tokens' => strlen(KbAnswerer::INSTRUCTIONS) + strlen(self::QUESTION) + 1024 + strlen($first."\n\n")]);

        $this->ask()->assertOk();

        $this->assertSame("资料：\n".$first."\n\n问题：".self::QUESTION, $this->responsesRequest()['input']);
    }

    public function test_guest_is_rejected(): void
    {
        Http::fake();

        $this->postJson('/ai/kb/answer', ['question' => self::QUESTION])->assertUnauthorized();
        Http::assertNothingSent();
    }
}
