<?php

namespace App\Rag;

/**
 * 6-6 Hybrid Search：把几路排序合成一路。
 *
 * 余弦相似度和 BM25 分数不在一个量纲上，不能直接相加。Reciprocal Rank Fusion 只看名次：
 * 每一路里第 r 名贡献 1 / (k + r)，各路相加。k 越大，名次靠前的优势越小。
 */
final class RankFusion
{
    /**
     * @param list<list<int>> $rankings 每一路是按相关度排好的 id 列表
     * @return array<int, float> id => 融合分数，从高到低；同分按 id
     */
    public static function reciprocalRank(array $rankings, int $k = 60): array
    {
        $scores = [];
        foreach ($rankings as $ranking) {
            foreach (array_values($ranking) as $index => $id) {
                $scores[$id] = ($scores[$id] ?? 0.0) + 1 / ($k + $index + 1);
            }
        }
        uksort($scores, static fn (int $a, int $b): int => [$scores[$b], $a] <=> [$scores[$a], $b]);

        return $scores;
    }
}
