# 第 6 章 RAG

> 文章尚未发布，代码先行。小节划分以发布后的文章为准，见 COURSE.md。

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
| 接口 `POST /ai/kb/answer` | `laravel/app/Http/Controllers/KbAnswerController.php` | `KbAnswerTest.php` |
| Python 对照（内存列表代替数据库） | `python/rag.py` | `python/test_rag.py` |
| Node 对照 | `node/rag.mjs` | `node/rag.test.mjs` |

## 测试里的向量是假的

Laravel 测试用 `tests/Support/FakeEmbeddings.php` 顶替 Embeddings 接口：按文本里相邻两字算一个 256 维向量，用词重合多的文本相似度高。它能验证「切块 → 入库 → 过滤 → 排序 → 评估」这条流程是否按约定工作，**不能说明真实模型的检索效果**。`evalset.json` 上 9/9 的命中率是对这个假向量而言的；换成真实模型后要重新跑评估，并把自己的问题加进测试集。Python / Node 测试用的是手写的三维向量。

## Token 计数

`ContextBudget`（1-2）要求各项 Token 数由调用方用所选模型的计数方式得到。仓库不引入分词库，默认的 `ByteUpperBoundTokenCounter` 用 UTF-8 字节数作上界：只会少装，不会超预算，中文内容大约浪费一半以上的空间。接入真实分词器时，实现 `TokenCounter` 并在 `AppServiceProvider` 里改绑定。

## 手动联调（会产生费用）

在 `laravel/.env` 填 `OPENAI_API_KEY`、`OPENAI_MODEL`、`OPENAI_EMBEDDING_MODEL` 后：

```bash
cd laravel && php artisan migrate && php artisan kb:index ../ch06-rag/docs
```

再登录并向 `/ai/kb/answer` 提交 `{"question": "..."}`。把某个用户的 `is_moderator` 改为 1，可以对比两种受众检索到的内容。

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

权限过滤仍然写在 `WHERE` 里。近似索引先取最近的若干条再应用过滤条件，过滤掉的多时返回可能不足 `top_k` 条，需要按 pgvector 文档调整查询参数或改用分区、部分索引。

以上 SQL 没有在本仓库里执行过，写法凭记忆，使用前请对照 pgvector 当前文档。
