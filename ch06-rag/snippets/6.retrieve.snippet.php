<?php
// 第 6 章：先按受众过滤，再算相似度排序。完整代码：laravel/app/Rag/KbRetriever.php

$scored = [];
$candidates = KbChunk::query()
    ->whereIn('audience', $audiences)
    ->where('embedding_model', $this->embeddings->model())
    ->orderBy('id')
    ->get();
foreach ($candidates as $chunk) {
    $score = Vector::cosine($vector, $chunk->embedding);
    if ($score >= $minScore) {
        $scored[] = ['chunk' => $chunk, 'score' => $score];
    }
}
// 分数相同时按 id，保证结果稳定
usort($scored, static fn (array $a, array $b): int => [$b['score'], $a['chunk']->id] <=> [$a['score'], $b['chunk']->id]);

return array_slice($scored, 0, max(0, $topK));
