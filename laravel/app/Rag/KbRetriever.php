<?php

namespace App\Rag;

use App\Models\KbChunk;
use App\Models\User;
use App\Services\OpenAiEmbeddings;

/**
 * 第 6 章 RAG：检索。
 *
 * 权限过滤发生在排序之前、在数据库查询里：提问者看不到的片段不参与打分，
 * 也就不会进入上下文。能看哪些受众由登录用户决定，不由问题或模型决定（接 3-4）。
 */
final class KbRetriever implements Retriever
{
    public function __construct(private readonly OpenAiEmbeddings $embeddings)
    {
    }

    /** @return list<string> */
    public static function audiencesFor(User $user): array
    {
        return $user->is_moderator ? ['public', 'moderators'] : ['public'];
    }

    /**
     * @param list<string> $audiences
     * @return list<array{chunk: KbChunk, score: float}> 按相似度从高到低
     */
    public function search(string $query, array $audiences, int $topK = 4, float $minScore = 0.0): array
    {
        [$vector] = $this->embeddings->embed([$query]);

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
    }
}
