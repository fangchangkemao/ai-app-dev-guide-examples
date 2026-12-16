<?php

namespace App\Rag;

use InvalidArgumentException;

final class Vector
{
    /**
     * 余弦相似度：两个向量夹角的余弦，1 表示方向相同。
     * 维度不同说明两个向量不是同一个 Embedding 模型产生的，不能比较，直接报错。
     *
     * @param list<float|int> $a
     * @param list<float|int> $b
     */
    public static function cosine(array $a, array $b): float
    {
        if ($a === [] || count($a) !== count($b)) {
            throw new InvalidArgumentException('向量维度不一致，无法比较');
        }

        $dot = $normA = $normB = 0.0;
        foreach ($a as $i => $value) {
            $dot += $value * $b[$i];
            $normA += $value * $value;
            $normB += $b[$i] * $b[$i];
        }
        if ($normA == 0.0 || $normB == 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }
}
