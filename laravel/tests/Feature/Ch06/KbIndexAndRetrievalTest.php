<?php

namespace Tests\Feature\Ch06;

use App\Models\KbChunk;
use App\Models\User;
use App\Rag\KbIndexer;
use App\Rag\KbRetriever;
use App\Rag\RetrievalEval;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** 第 6 章 RAG：入库、检索、权限过滤、检索评估。 */
class KbIndexAndRetrievalTest extends KbTestCase
{
    public function test_indexing_stores_chunks_with_source_position_and_vectors(): void
    {
        $this->fakeEmbeddings();

        $count = app(KbIndexer::class)->index('faq.md', '常见问题', 'public', "# 常见问题\n\n## 退款\n\n7 天内可以退款。\n\n## 发票\n\n在订单页申请。");

        $this->assertSame(2, $count);
        $chunk = KbChunk::query()->orderBy('id')->first();
        $this->assertSame(['faq.md', 'public', '常见问题 > 退款', 5, 5, '7 天内可以退款。', 'test-embedding'],
            [$chunk->document, $chunk->audience, $chunk->heading, $chunk->start_line, $chunk->end_line, $chunk->content, $chunk->embedding_model]);
        $this->assertCount(256, $chunk->embedding);

        // 一篇文档一次请求；送去向量化的文本带着标题路径
        Http::assertSentCount(1);
        $request = Http::recorded()[0][0];
        $this->assertSame('https://api.openai.com/v1/embeddings', $request->url());
        $this->assertSame(['model', 'input', 'encoding_format'], array_keys($request->data()));
        $this->assertSame("常见问题\n常见问题 > 退款\n\n7 天内可以退款。", $request['input'][0]);
    }

    public function test_reindexing_a_document_replaces_its_chunks(): void
    {
        $this->fakeEmbeddings();
        $indexer = app(KbIndexer::class);
        $indexer->index('a.md', 'A', 'public', "# A\n\n旧内容");
        $indexer->index('b.md', 'B', 'public', "# B\n\n不相关");

        $indexer->index('a.md', 'A', 'public', "# A\n\n新内容");

        $this->assertSame(['新内容'], KbChunk::query()->where('document', 'a.md')->pluck('content')->all());
        $this->assertSame(1, KbChunk::query()->where('document', 'b.md')->count());
    }

    public function test_old_chunks_survive_when_embedding_fails(): void
    {
        KbChunk::create(['document' => 'a.md', 'title' => 'A', 'audience' => 'public', 'heading' => 'A', 'start_line' => 3,
            'end_line' => 3, 'content' => '旧内容', 'embedding' => [1.0], 'embedding_model' => 'test-embedding']);

        Http::fake(['api.openai.com/v1/embeddings' => Http::response(['error' => ['message' => 'x']], 500)]);
        try {
            app(KbIndexer::class)->index('a.md', 'A', 'public', "# A\n\n新内容");
            $this->fail('应当抛出异常');
        } catch (RequestException) {
        }

        $this->assertSame(['旧内容'], KbChunk::query()->pluck('content')->all());
    }

    public function test_a_response_with_missing_vectors_is_rejected(): void
    {
        Http::fake(['api.openai.com/v1/embeddings' => Http::response(['data' => [['index' => 0, 'embedding' => [0.1]]]])]);

        $this->expectException(RuntimeException::class);
        app(KbIndexer::class)->index('a.md', 'A', 'public', "# A\n\n## 一\n\n甲\n\n## 二\n\n乙");
    }

    public function test_vectors_are_put_back_by_index_not_by_arrival_order(): void
    {
        Http::fake(['api.openai.com/v1/embeddings' => Http::response(['data' => [
            ['index' => 1, 'embedding' => [0.0, 1.0]],
            ['index' => 0, 'embedding' => [1.0, 0.0]],
        ]])]);

        app(KbIndexer::class)->index('a.md', 'A', 'public', "# A\n\n## 一\n\n甲\n\n## 二\n\n乙");

        $this->assertEquals([[1.0, 0.0], [0.0, 1.0]], KbChunk::query()->orderBy('id')->get()->pluck('embedding')->all());
    }

    public function test_search_returns_the_most_similar_chunks_first(): void
    {
        $this->fakeEmbeddings();
        $this->indexSampleDocs();

        $results = app(KbRetriever::class)->search('购买后多少天内可以申请退款', ['public'], 3);

        $this->assertCount(3, $results);
        $this->assertSame('课程常见问题 > 退款', $results[0]['chunk']->heading);
        $this->assertGreaterThanOrEqual($results[1]['score'], $results[0]['score']);
        $this->assertGreaterThanOrEqual($results[2]['score'], $results[1]['score']);
    }

    public function test_chunks_the_asker_may_not_see_never_enter_the_ranking(): void
    {
        $this->fakeEmbeddings();
        $this->indexSampleDocs();
        $question = '广告帖和引战帖怎么处理';
        $retriever = app(KbRetriever::class);

        $member = $retriever->search($question, KbRetriever::audiencesFor(User::factory()->create()), 50);
        $moderator = $retriever->search($question, KbRetriever::audiencesFor(User::factory()->create(['is_moderator' => true])), 50);

        $this->assertNotContains('moderators', array_map(fn ($r) => $r['chunk']->audience, $member));
        $this->assertSame('版主手册 > 违规帖处理', $moderator[0]['chunk']->heading);
    }

    public function test_chunks_embedded_with_another_model_are_ignored(): void
    {
        $this->fakeEmbeddings();
        $this->indexSampleDocs();

        config(['services.openai.embedding_model' => 'another-embedding']);

        $this->assertSame([], app(KbRetriever::class)->search('退款', ['public']));
    }

    public function test_min_score_drops_weak_matches(): void
    {
        $this->fakeEmbeddings();
        $this->indexSampleDocs();

        $this->assertSame([], app(KbRetriever::class)->search('今天天气怎么样', ['public'], 4, 0.9));
    }

    public function test_retrieval_hit_rate_on_the_small_eval_set(): void
    {
        $this->fakeEmbeddings();
        $this->indexSampleDocs();
        $cases = json_decode(file_get_contents(base_path('../ch06-rag/evalset.json')), true, 512, JSON_THROW_ON_ERROR);

        $report = RetrievalEval::run(app(KbRetriever::class), $cases, 3, 0.0);

        // 只请求了（假的）Embeddings 接口，没有请求生成模型
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/v1/responses'));
        $this->assertSame([], $report['misses']);
        $this->assertSame([9, 9, 1.0], [$report['total'], $report['hits'], $report['hit_rate']]);
    }

    public function test_eval_reports_the_questions_it_missed(): void
    {
        $this->fakeEmbeddings();
        $this->indexSampleDocs();
        $cases = [['question' => '电子发票会发送到哪里', 'audiences' => ['public'],
            'expect' => ['document' => 'course-faq.md', 'heading' => '不存在的小节'], 'should_find' => true]];

        $report = RetrievalEval::run(app(KbRetriever::class), $cases, 3, 0.0);

        $this->assertSame([0.0, ['电子发票会发送到哪里']], [$report['hit_rate'], $report['misses']]);
    }
}
