# 第 6 章 RAG

> 文章尚未发布，代码先行。6-6、6-7 按文章标题对应；其余小节划分以发布后的文章为准，见 COURSE.md。

任务：用户向课程社区的知识库提问，应用检索出相关片段，让模型只依据这些片段回答并标出依据。示例文档在 `docs/`（两篇公开、一篇仅版主可见）。

| 内容 | 代码 | 测试 |
|---|---|---|
| 切块：按标题分段，再按长度装箱；片段带标题路径和起止行号 | `laravel/app/Rag/MarkdownChunker.php`；基准结果 `chunks.expected.json`（三种语言共用） | `tests/Unit/Ch06/MarkdownChunkerTest.php` |
| 向量化：Embeddings 接口，按 `index` 放回原位，数量不符就拒绝 | `laravel/app/Services/OpenAiEmbeddings.php` | `tests/Feature/Ch06/KbIndexAndRetrievalTest.php` |
| 入库：先拿到全部向量，再在事务里整篇替换 | `laravel/app/Rag/KbIndexer.php`、`app/Models/KbChunk.php`、`app/Console/Commands/KbIndex.php`、迁移 `2026_12_17_000000_create_kb_chunks_table.php` | 同上 |
| 检索：SQLite 存向量，PHP 算余弦相似度 | `laravel/app/Rag/Vector.php`、`KbRetriever.php`；节选 `snippets/6.retrieve.snippet.php` | 同上、`tests/Unit/Ch06/VectorAndCitationsTest.php` |
| 权限：按提问者的受众在查询里过滤，看不到的片段不参与排序（接 3-4） | `KbRetriever::audiencesFor()`、`search()` | `test_chunks_the_asker_may_not_see_never_enter_the_ranking`、`test_moderator_only_material_is_never_sent_for_an_ordinary_member` |
| 组装上下文：按相关度装入，受 1-2 的 `ContextBudget` 约束 | `laravel/app/Rag/ContextAssembler.php`、`TokenCounter.php`、`ByteUpperBoundTokenCounter.php` | `test_material_is_trimmed_to_the_context_budget` |
| 带引用的回答；编号对不回本次片段就整条拒绝；没有资料时不请求模型 | `laravel/app/Services/KbAnswerer.php`、`app/Rag/Citations.php`；节选 `snippets/6.citations.snippet.php` | `tests/Feature/Ch06/KbAnswerTest.php`、`VectorAndCitationsTest.php` |
| 检索评估：小测试集上的命中率，不请求生成模型 | `laravel/app/Rag/RetrievalEval.php`、`evalset.json` | `test_retrieval_hit_rate_on_the_small_eval_set` |
| **6-6 Hybrid Search**：关键词（BM25）与向量各取一批，按名次融合（RRF）；两路都带受众过滤 | `laravel/app/Rag/KeywordSearch.php`、`RankFusion.php`、`HybridRetriever.php`、`Retriever.php`；节选 `snippets/6-6.rank-fusion.snippet.php` | `tests/Unit/Ch06/KeywordAndFusionTest.php`、`tests/Feature/Ch06/HybridAndRerankTest.php` |
| **6-7 Reranking**：多取一批候选，让模型重排；排序不可信或请求失败时退回原顺序 | `laravel/app/Rag/LlmReranker.php`、`RerankingRetriever.php`；节选 `snippets/6-7.rerank-order.snippet.php` | 同上 |
| 检索方式由配置选择（`RAG_RETRIEVER`、`RAG_RERANK`） | `laravel/app/Providers/AppServiceProvider.php`、`config/services.php` 的 `rag` | `test_config_selects_the_retriever_behind_the_answer_endpoint`、`test_answer_endpoint_uses_hybrid_and_rerank_when_enabled` |
| 接口 `POST /ai/kb/answer` | `laravel/app/Http/Controllers/KbAnswerController.php` | `KbAnswerTest.php` |
| Python 对照（内存列表代替数据库） | `python/rag.py` | `python/test_rag.py` |
| Node 对照 | `node/rag.mjs` | `node/rag.test.mjs` |

## 测试里的向量是假的

Laravel 测试用 `tests/Support/FakeEmbeddings.php` 顶替 Embeddings 接口：按文本里相邻两字算一个 256 维向量，用词重合多的文本相似度高。它能验证「切块 → 入库 → 过滤 → 排序 → 评估」这条流程是否按约定工作，**不能说明真实模型的检索效果**。`evalset.json` 上 9/9 的命中率是对这个假向量而言的；换成真实模型后要重新跑评估，并把自己的问题加进测试集。Python / Node 测试用的是手写的三维向量。

## 6-6 混合检索

向量检索按向量的余弦相似度排序，关键词检索按查询里的词是否原样出现在片段里打分。`test_keyword_search_finds_the_exact_term_that_vectors_miss` 构造了一个只有关键词这一路能找到的片段（含报错码、向量与查询正交）；真实向量模型对这类词表现如何，本仓库没有测过。`HybridRetriever` 两路各取 20 条候选，用 Reciprocal Rank Fusion 合并：每一路里第 r 名贡献 `1 / (60 + r)`，相加后排序。只用名次、不用原始分数，是因为余弦相似度和 BM25 不在一个量纲上。

- 关键词这一路不引入分词库：英文、数字、下划线连成的串算一个词，中文按相邻两字切。它是示例用的最小实现，数据量上去后换成数据库的全文索引（PostgreSQL 的 `tsvector`、MySQL 的 FULLTEXT、SQLite 的 FTS5）或搜索引擎，`KeywordSearch::search()` 的返回形状不变。
- 两路查询都带 `whereIn('audience', ...)`，提问者看不到的片段在哪一路都不参与打分。
- `min_score` 只作用在向量那一路；融合后的分数只能比较名次，不能和余弦相似度比大小。
- 融合常数 60、每路 20 条是示例取值，没有在真实数据上调过。

## 6-7 重排序

`RerankingRetriever` 先让里层检索多取 `rerank_pool`（12）条，再把问题和每条候选的开头 400 字交给模型排序，最后只留 `top_k` 条。多了一次模型调用；重排后的顺序是否比第一轮更准，取决于模型和数据，本仓库没有测过。

- 重排序只改变顺序。模型返回的编号超出范围、有重复、一个都没列、不是约定形状，或者请求失败，都退回第一轮的顺序，回答照常进行。
- 模型没列出的候选接在后面，不会被删掉。
- 示例用的是通用生成模型。专门的重排序模型（cross-encoder 或服务商的 rerank 接口）是另一种做法，本仓库没有接，也没有比较过两者的费用和速度；换的时候实现同样的 `rerank()` 即可。

## Token 计数

`ContextBudget`（1-2）要求各项 Token 数由调用方用所选模型的计数方式得到。仓库不引入分词库，默认的 `ByteUpperBoundTokenCounter` 用 UTF-8 字节数代替 Token 数。分词器按字节合并（每个 Token 至少覆盖一个字节）时，字节数不小于 Token 数，按它装箱不会超预算，但会少装；所选模型的分词器是否满足这个前提、少装多少，本仓库都没有核对。接入真实分词器时，实现 `TokenCounter` 并在 `AppServiceProvider` 里改绑定。

## 手动联调（会产生费用）

在 `laravel/.env` 填 `OPENAI_API_KEY`、`OPENAI_MODEL`、`OPENAI_EMBEDDING_MODEL` 后：

```bash
cd laravel && php artisan migrate && php artisan kb:index ../ch06-rag/docs
```

再登录并向 `/ai/kb/answer` 提交 `{"question": "..."}`。在 `.env` 里设 `RAG_RETRIEVER=hybrid`、`RAG_RERANK=true` 可以对比三种检索方式。把某个用户的 `is_moderator` 改为 1，可以对比两种受众检索到的内容。

## 换成 pgvector

示例把向量存成 JSON、把候选片段全部读进 PHP 再算相似度，片段多了以后每次提问都是全表扫描。数据量上去后，把相似度计算交给数据库。以 PostgreSQL 的 pgvector 扩展为例，改动集中在三处，其余代码（切块、权限、预算、引用检查、评估）不变：

1. 迁移：`embedding` 列改成向量类型，维度写所用 Embedding 模型的输出维度，并建近似最近邻索引。

   ```sql
   CREATE EXTENSION IF NOT EXISTS vector;
   ALTER TABLE kb_chunks ADD COLUMN embedding_vec vector(1536); -- 维度以所用模型为准
   CREATE INDEX kb_chunks_embedding_idx ON kb_chunks USING hnsw (embedding_vec vector_cosine_ops);
   ```

2. `KbRetriever::search()`：过滤条件不变，排序交给数据库。`<=>` 是余弦距离，相似度 = 1 − 距离。

   ```sql
   SELECT *, 1 - (embedding_vec <=> :query) AS score
   FROM kb_chunks
   WHERE audience = ANY(:audiences) AND embedding_model = :model
   ORDER BY embedding_vec <=> :query
   LIMIT :top_k;
   ```

3. `KbIndexer`：写入时把向量格式化成 `[0.1,0.2,...]` 字符串绑定到该列。

权限过滤仍然写在 `WHERE` 里。近似索引与 `WHERE` 过滤一起用时能否取满 `top_k` 条，本仓库没有验证，使用前请查 pgvector 文档。

以上 SQL 没有在本仓库里执行过，写法凭记忆，使用前请对照 pgvector 当前文档。
