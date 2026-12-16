<?php

namespace App\Rag;

/**
 * 第 6 章 RAG：检索评估。只看「该找到的片段有没有进前 K 条」，不请求生成模型。
 *
 * 回答不好时先看这个数：命中率低是检索的问题（切块、向量、过滤），改 Prompt 没有用。
 */
final class RetrievalEval
{
    /**
     * @param list<array{question: string, audiences: list<string>, expect: array{document: string, heading: string}, should_find: bool}> $cases
     *        should_find 为 false 表示这个受众不应该检索到该片段（用来测权限过滤）
     * @return array{total: int, hits: int, hit_rate: float, misses: list<string>}
     */
    public static function run(KbRetriever $retriever, array $cases, int $topK, float $minScore): array
    {
        $misses = [];
        foreach ($cases as $case) {
            $results = $retriever->search($case['question'], $case['audiences'], $topK, $minScore);
            $found = array_filter($results, static fn (array $r): bool => $r['chunk']->document === $case['expect']['document']
                && $r['chunk']->heading === $case['expect']['heading']) !== [];
            if ($found !== $case['should_find']) {
                $misses[] = $case['question'];
            }
        }
        $total = count($cases);

        return [
            'total' => $total,
            'hits' => $total - count($misses),
            'hit_rate' => $total === 0 ? 0.0 : (float) (($total - count($misses)) / $total),
            'misses' => $misses,
        ];
    }
}
