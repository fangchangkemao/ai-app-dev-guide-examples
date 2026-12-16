<?php

namespace Tests\Unit\Ch06;

use App\Rag\KeywordSearch;
use App\Rag\LlmReranker;
use App\Rag\RankFusion;
use PHPUnit\Framework\TestCase;

/** 6-6 分词与名次融合、6-7 重排序结果的检查：都是纯函数。 */
class KeywordAndFusionTest extends TestCase
{
    public function test_terms_keep_identifiers_whole_and_split_chinese_into_bigrams(): void
    {
        $this->assertSame(
            ['迁移', '移报', '报错', 'could', 'not', 'find', 'driver', 'pdo_sqlite', '扩展'],
            KeywordSearch::terms('迁移报错 `could not find driver`，PDO_SQLITE 扩展'),
        );
        $this->assertSame(['8', '5', '版'], KeywordSearch::terms('8.5 版'));
        $this->assertSame([], KeywordSearch::terms('？！ ...'));
    }

    public function test_fusion_rewards_items_that_several_rankings_agree_on(): void
    {
        $fused = RankFusion::reciprocalRank([[10, 20, 30], [30, 40]], k: 60);

        // 30 在两路里都出现（第 3 名 + 第 1 名），超过只在一路里排第 1 的 10
        $this->assertSame([30, 10, 20, 40], array_keys($fused)); // 20 和 40 同分，按 id
        $this->assertEqualsWithDelta(1 / 63 + 1 / 61, $fused[30], 1e-12);
        $this->assertEqualsWithDelta(1 / 61, $fused[10], 1e-12);
    }

    public function test_fusion_breaks_ties_by_id_and_accepts_an_empty_ranking(): void
    {
        $this->assertSame([3, 7], array_keys(RankFusion::reciprocalRank([[7], [3]])));
        $this->assertSame([5], array_keys(RankFusion::reciprocalRank([[5], []])));
        $this->assertSame([], RankFusion::reciprocalRank([[], []]));
    }

    public function test_rerank_order_appends_unlisted_candidates_in_their_original_order(): void
    {
        $this->assertSame([3, 1, 2, 4], LlmReranker::order([3, 1], 4));
        $this->assertSame([2, 1], LlmReranker::order([2, 1], 2));
    }

    public function test_rerank_order_rejects_numbers_it_cannot_trust(): void
    {
        foreach ([[5], [0], [1, 1], ['1'], [1.0], [], null, 'x', ['a' => 1]] as $bad) {
            $this->assertNull(LlmReranker::order($bad, 4), json_encode($bad));
        }
    }
}
