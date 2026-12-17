<?php

namespace Tests\Feature\Ch06;

use App\Models\KbChunk;
use App\Models\User;
use App\Rag\HybridRetriever;
use App\Rag\KbRetriever;
use App\Rag\KeywordSearch;
use App\Rag\LlmReranker;
use App\Rag\RerankingRetriever;
use App\Rag\RetrievalEval;
use App\Rag\Retriever;
use Illuminate\Support\Facades\Http;

/** 6-6 Hybrid Search、6-7 Reranking。 */
class HybridAndRerankTest extends KbTestCase
{
    private const QUERY = 'ERR_KB_4012 是什么问题';

    /** 向量由测试直接指定：查询的向量固定是 [1, 0, 0]。 */
    private function seedChunks(): void
    {
        Http::fake(['api.openai.com/v1/embeddings' => Http::response(['data' => [['index' => 0, 'embedding' => [1.0, 0.0, 0.0]]]])]);

        $rows = [
            // 向量最像，但没有那个报错码
            ['一般排查', '先确认数据库连接配置，再查看应用日志。', [1.0, 0.0, 0.0], 'public'],
            // 有报错码，向量与查询正交（测试里直接指定的，不代表真实模型的表现）
            ['报错码对照', 'ERR_KB_4012 表示索引里的向量维度与当前模型不一致。', [0.0, 1.0, 0.0], 'public'],
            ['缓存', '清理配置缓存后重新启动队列进程。', [0.9, 0.1, 0.0], 'public'],
            // 两路都排得上，但只有版主能看
            ['内部处理记录', 'ERR_KB_4012 的内部处理办法：重建索引。', [1.0, 0.0, 0.0], 'moderators'],
        ];
        foreach ($rows as $index => [$heading, $content, $embedding, $audience]) {
            KbChunk::create(['document' => 'errors.md', 'title' => '排错', 'audience' => $audience, 'heading' => $heading,
                'start_line' => $index + 1, 'end_line' => $index + 1, 'content' => $content,
                'embedding' => $embedding, 'embedding_model' => 'test-embedding']);
        }
    }

    private function headings(array $results): array
    {
        return array_map(static fn (array $r): string => $r['chunk']->heading, $results);
    }

    private function modelSays(array|string $payload): \GuzzleHttp\Promise\PromiseInterface
    {
        $text = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_UNICODE);

        return Http::response(['status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]]);
    }

    public function test_keyword_search_finds_the_exact_term_that_vectors_miss(): void
    {
        $this->seedChunks();

        $this->assertSame(['一般排查', '缓存'], $this->headings(app(KbRetriever::class)->search(self::QUERY, ['public'], 4, 0.2)));
        $this->assertSame(['报错码对照'], $this->headings(app(KeywordSearch::class)->search(self::QUERY, ['public'], 4)));
    }

    public function test_hybrid_merges_both_rankings_by_rank(): void
    {
        $this->seedChunks();

        $results = app(HybridRetriever::class)->search(self::QUERY, ['public'], 3, 0.2);

        // 两路的第 1 名同分，按 id；向量那一路的第 2 名排最后
        $this->assertSame(['一般排查', '报错码对照', '缓存'], $this->headings($results));
        $this->assertEqualsWithDelta(1 / 61, $results[0]['score'], 1e-12);
        $this->assertEqualsWithDelta(1 / 62, $results[2]['score'], 1e-12);
    }

    public function test_hybrid_applies_the_audience_filter_to_both_rankings(): void
    {
        $this->seedChunks();
        $hybrid = app(HybridRetriever::class);

        $member = $hybrid->search(self::QUERY, KbRetriever::audiencesFor(User::factory()->create()), 10);
        $moderator = $hybrid->search(self::QUERY, KbRetriever::audiencesFor(User::factory()->create(['is_moderator' => true])), 10);

        $this->assertNotContains('内部处理记录', $this->headings($member));
        // 版主能看：这一片在两路里都靠前，融合后排第一
        $this->assertSame('内部处理记录', $moderator[0]['chunk']->heading);
    }

    public function test_hybrid_keeps_the_hit_rate_on_the_eval_set(): void
    {
        $this->fakeEmbeddings();
        $this->indexSampleDocs();
        $cases = json_decode(file_get_contents(base_path('../ch06-rag/evalset.json')), true, 512, JSON_THROW_ON_ERROR);

        $report = RetrievalEval::run(app(HybridRetriever::class), $cases, 3, 0.0);

        $this->assertSame([], $report['misses']);
    }

    public function test_reranker_reorders_the_candidates_and_keeps_only_top_k(): void
    {
        $this->seedChunks();
        Http::fake(['api.openai.com/v1/responses' => $this->modelSays(['ranking' => [2, 1]])]);
        $retriever = new RerankingRetriever(app(HybridRetriever::class), app(LlmReranker::class), 3);

        $results = $retriever->search(self::QUERY, ['public'], 2, 0.2);

        $this->assertSame(['报错码对照', '一般排查'], $this->headings($results));

        $request = collect(Http::recorded())->map(fn ($pair) => $pair[0])->first(fn ($r) => str_contains($r->url(), '/v1/responses'));
        $this->assertSame(LlmReranker::INSTRUCTIONS, $request['instructions']);
        $this->assertSame(LlmReranker::schema(), $request['text']['format']['schema']);
        // 发给模型的是第一轮取回的 3 条候选，编号从 1 开始
        $this->assertStringStartsWith('问题：'.self::QUERY."\n\n候选：\n[1] 一般排查\n", $request['input']);
        $this->assertStringContainsString("\n\n[3] 缓存\n", $request['input']);
        $this->assertStringNotContainsString('内部处理记录', $request['input']);
        $this->assertFalse($request['store']);
    }

    public static function untrustworthyRerankings(): array
    {
        return [
            '编号超出范围' => [['ranking' => [9, 1]]],
            '编号重复' => [['ranking' => [1, 1]]],
            '一个都没列' => [['ranking' => []]],
            '不是约定的形状' => ['排序如下：2, 1'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('untrustworthyRerankings')]
    public function test_untrustworthy_reranking_falls_back_to_the_original_order(array|string $payload): void
    {
        $this->seedChunks();
        Http::fake(['api.openai.com/v1/responses' => $this->modelSays($payload)]);
        $retriever = new RerankingRetriever(app(HybridRetriever::class), app(LlmReranker::class), 3);

        $this->assertSame(['一般排查', '报错码对照'], $this->headings($retriever->search(self::QUERY, ['public'], 2, 0.2)));
    }

    public function test_a_failed_rerank_request_does_not_fail_the_search(): void
    {
        $this->seedChunks();
        Http::fake(['api.openai.com/v1/responses' => Http::response(['error' => ['message' => 'overloaded']], 503)]);
        $retriever = new RerankingRetriever(app(KbRetriever::class), app(LlmReranker::class), 3);

        $this->assertSame(['一般排查', '缓存'], $this->headings($retriever->search(self::QUERY, ['public'], 2, 0.2)));
    }

    public function test_a_single_candidate_is_not_sent_for_reranking(): void
    {
        $this->seedChunks();
        $retriever = new RerankingRetriever(app(KeywordAsRetriever::class), app(LlmReranker::class), 3);

        $this->assertSame(['报错码对照'], $this->headings($retriever->search(self::QUERY, ['public'], 2)));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/v1/responses'));
    }

    public function test_config_selects_the_retriever_behind_the_answer_endpoint(): void
    {
        $this->assertInstanceOf(KbRetriever::class, app(Retriever::class));

        config(['services.rag.retriever' => 'hybrid']);
        $this->assertInstanceOf(HybridRetriever::class, app(Retriever::class));

        config(['services.rag.rerank' => true]);
        $this->assertInstanceOf(RerankingRetriever::class, app(Retriever::class));
    }

    public function test_answer_endpoint_uses_hybrid_and_rerank_when_enabled(): void
    {
        $this->seedChunks();
        config(['services.rag.retriever' => 'hybrid', 'services.rag.rerank' => true, 'services.rag.top_k' => 2]);
        Http::fake(['api.openai.com/v1/responses' => Http::sequence()
            ->push(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"ranking":[2]}']]]]])
            ->push(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text',
                'text' => json_encode(['answerable' => true, 'answer' => '向量维度与当前模型不一致 [1]。', 'citations' => [1]], JSON_UNESCAPED_UNICODE)]]]]]),
        ]);

        $this->actingAs(User::factory()->create())->postJson('/ai/kb/answer', ['question' => self::QUERY])
            ->assertOk()
            ->assertJsonPath('citations.0.heading', '报错码对照');
    }
}

/** 只为上面一条测试：把关键词检索包成 Retriever，得到「只有一条候选」的情形。 */
final class KeywordAsRetriever implements Retriever
{
    public function __construct(private readonly KeywordSearch $keyword)
    {
    }

    public function search(string $query, array $audiences, int $topK = 4, float $minScore = 0.0): array
    {
        return $this->keyword->search($query, $audiences, $topK);
    }
}
