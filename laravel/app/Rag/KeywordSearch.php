<?php

namespace App\Rag;

use App\Models\KbChunk;

/**
 * 6-6 Hybrid Search：关键词检索这一路，BM25 打分，在 PHP 里算。
 *
 * 向量检索按向量相似度排序；这一路按查询里的词是否原样出现在片段里打分，
 * 用来找报错码、配置项名、版本号这类要一字不差匹配的词。分词不引入分词库：英文数字按词，中文按相邻两字。
 */
final class KeywordSearch
{
    private const K1 = 1.2;

    private const B = 0.75;

    /** @return list<string> */
    public static function terms(string $text): array
    {
        $terms = [];
        preg_match_all('/[a-z0-9_]+|\p{Han}+/u', mb_strtolower($text), $matches);
        foreach ($matches[0] as $run) {
            if (preg_match('/\A[a-z0-9_]+\z/', $run) === 1) {
                $terms[] = $run;

                continue;
            }
            $chars = mb_str_split($run);
            if (count($chars) === 1) {
                $terms[] = $run;
            }
            for ($i = 0; $i < count($chars) - 1; $i++) {
                $terms[] = $chars[$i].$chars[$i + 1];
            }
        }

        return $terms;
    }

    /**
     * @param list<string> $audiences
     * @return list<array{chunk: KbChunk, score: float}> 只含至少命中一个词的片段，按 BM25 从高到低
     */
    public function search(string $query, array $audiences, int $topK = 4): array
    {
        $queryTerms = array_values(array_unique(self::terms($query)));
        // 与向量检索用同一个过滤条件：看不到的片段不参与打分，也不计入词频统计
        $chunks = KbChunk::query()->whereIn('audience', $audiences)->orderBy('id')->get();
        if ($queryTerms === [] || $chunks->isEmpty()) {
            return [];
        }

        $frequencies = [];
        $lengths = [];
        $documentFrequency = array_fill_keys($queryTerms, 0);
        foreach ($chunks as $chunk) {
            $terms = self::terms($chunk->heading.' '.$chunk->content);
            $counts = array_count_values($terms);
            $frequencies[$chunk->id] = $counts;
            $lengths[$chunk->id] = count($terms);
            foreach ($queryTerms as $term) {
                $documentFrequency[$term] += isset($counts[$term]) ? 1 : 0;
            }
        }
        $total = count($chunks);
        $averageLength = max(1.0, array_sum($lengths) / $total);

        $scored = [];
        foreach ($chunks as $chunk) {
            $score = 0.0;
            foreach ($queryTerms as $term) {
                $tf = $frequencies[$chunk->id][$term] ?? 0;
                if ($tf === 0) {
                    continue;
                }
                $idf = log(1 + ($total - $documentFrequency[$term] + 0.5) / ($documentFrequency[$term] + 0.5));
                $score += $idf * $tf * (self::K1 + 1)
                    / ($tf + self::K1 * (1 - self::B + self::B * $lengths[$chunk->id] / $averageLength));
            }
            if ($score > 0.0) {
                $scored[] = ['chunk' => $chunk, 'score' => $score];
            }
        }
        usort($scored, static fn (array $a, array $b): int => [$b['score'], $a['chunk']->id] <=> [$a['score'], $b['chunk']->id]);

        return array_slice($scored, 0, max(0, $topK));
    }
}
