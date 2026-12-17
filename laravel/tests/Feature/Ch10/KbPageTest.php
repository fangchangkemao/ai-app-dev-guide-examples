<?php

namespace Tests\Feature\Ch10;

use App\Models\KbChunk;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Ch06\KbTestCase;

/** 10-5 RAG 知识库：入库命令 + 带引用的问答页。接口和检索都是第 6 章的。 */
class KbPageTest extends KbTestCase
{
    public function test_index_command_then_answer_with_citations(): void
    {
        $this->fakeEmbeddings(['api.openai.com/v1/responses' => Http::response(['status' => 'completed', 'output' => [['type' => 'message',
            'content' => [['type' => 'output_text', 'text' => json_encode(['answerable' => true, 'answer' => '购买后 7 天内可以申请退款 [1]。', 'citations' => [1]], JSON_UNESCAPED_UNICODE)]]]]])]);

        $this->artisan('kb:index', ['directory' => base_path('../ch06-rag/docs')])
            ->expectsOutputToContain('course-faq.md')->assertSuccessful();
        $this->assertGreaterThan(0, KbChunk::query()->where('document', 'course-faq.md')->count());

        $this->actingAs(User::factory()->create())->postJson('/ai/kb/answer', ['question' => '购买后多少天内可以申请退款'])
            ->assertOk()->assertJsonPath('citations.0.document', 'course-faq.md')->assertJsonPath('citations.0.heading', '课程常见问题 > 退款');
    }

    public function test_page_posts_to_the_chapter_6_endpoint_and_renders_answers_as_text(): void
    {
        $this->get('/ai/kb')->assertRedirect('/login');

        $html = $this->actingAs(User::factory()->create())->get('/ai/kb')->assertOk()->getContent();
        $this->assertStringContainsString("fetch('/ai/kb/answer'", $html);
        // 回答、文档名一律当文本写入页面
        $this->assertStringNotContainsString('innerHTML', $html);
        foreach (['data.text', 'data.answerable', 'c.document', 'c.heading', 'c.start_line', 'c.end_line', 'c.number'] as $field) {
            $this->assertStringContainsString($field, $html);
        }
    }
}
