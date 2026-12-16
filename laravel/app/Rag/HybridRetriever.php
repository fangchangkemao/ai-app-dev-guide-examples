<?php

namespace App\Rag;

/**
 * 6-6 Hybrid Search：向量和关键词各取一批候选，按名次融合后取前几条。
 *
 * 两路都带着同一份受众过滤；融合只是重新排序，不会把任何一路都没给出的片段放进来。
 */
final class HybridRetriever implements Retriever
{
    /** 每一路取多少候选去融合 */
    public const POOL = 20;

    public function __construct(
        private readonly KbRetriever $vector,
        private readonly KeywordSearch $keyword,
    ) {
    }

    /**
     * $minScore 只作用在向量那一路（余弦相似度）；关键词那一路的门槛是「至少命中一个词」。
     * 返回的 score 是融合分数，只能用来比较名次，不能和余弦相似度比大小。
     */
    public function search(string $query, array $audiences, int $topK = 4, float $minScore = 0.0): array
    {
        $byVector = $this->vector->search($query, $audiences, self::POOL, $minScore);
        $byKeyword = $this->keyword->search($query, $audiences, self::POOL);

        $chunks = [];
        foreach ([...$byVector, ...$byKeyword] as $result) {
            $chunks[$result['chunk']->id] = $result['chunk'];
        }
        $ids = static fn (array $results): array => array_map(static fn (array $r): int => $r['chunk']->id, $results);
        $fused = RankFusion::reciprocalRank([$ids($byVector), $ids($byKeyword)]);

        $results = [];
        foreach (array_slice($fused, 0, max(0, $topK), true) as $id => $score) {
            $results[] = ['chunk' => $chunks[$id], 'score' => $score];
        }

        return $results;
    }
}
