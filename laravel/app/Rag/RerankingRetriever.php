<?php

namespace App\Rag;

/** 6-7 Reranking：先多取一批候选，再重排序，最后只留前几条。 */
final class RerankingRetriever implements Retriever
{
    public function __construct(
        private readonly Retriever $inner,
        private readonly LlmReranker $reranker,
        private readonly int $pool,
    ) {
    }

    public function search(string $query, array $audiences, int $topK = 4, float $minScore = 0.0): array
    {
        $candidates = $this->inner->search($query, $audiences, max($topK, $this->pool), $minScore);

        return $this->reranker->rerank($query, $candidates, $topK);
    }
}
