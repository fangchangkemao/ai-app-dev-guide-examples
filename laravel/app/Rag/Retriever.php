<?php

namespace App\Rag;

use App\Models\KbChunk;

/**
 * 第 6 章 RAG：检索方式的共同形状。向量检索、混合检索、带重排序的检索都实现它，
 * 回答那一侧（KbAnswerer）不用知道背后是哪一种。
 */
interface Retriever
{
    /**
     * @param list<string> $audiences 提问者能看的受众；过滤必须发生在排序之前
     * @return list<array{chunk: KbChunk, score: float}> 从最相关到最不相关
     */
    public function search(string $query, array $audiences, int $topK = 4, float $minScore = 0.0): array;
}
