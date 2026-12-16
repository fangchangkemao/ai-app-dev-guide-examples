<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * 2-6「成本控制」的简化文本计费公式：
 *
 *   估算费用 = (I - C) × Pi / 1,000,000 + C × Pc / 1,000,000 + O × Po / 1,000,000
 *
 * 缓存输入 C 是输入总量 I 的子集。单价由调用方传入（每百万 Token），
 * 仓库不内置任何真实模型的报价；缓存写入、长上下文档位、工具等费用不在此公式内。
 */
final class UsageCost
{
    /**
     * @param array{input: float|int, cached_input: float|int, output: float|int} $pricePerMillion
     */
    public static function estimate(int $inputTokens, int $cachedInputTokens, int $outputTokens, array $pricePerMillion): float
    {
        if ($inputTokens < 0 || $cachedInputTokens < 0 || $outputTokens < 0) {
            throw new InvalidArgumentException('Token 数不能为负');
        }
        if ($cachedInputTokens > $inputTokens) {
            throw new InvalidArgumentException('缓存输入是输入总量的子集，不能大于输入总量');
        }

        return (($inputTokens - $cachedInputTokens) * $pricePerMillion['input']
            + $cachedInputTokens * $pricePerMillion['cached_input']
            + $outputTokens * $pricePerMillion['output']) / 1_000_000;
    }

    /**
     * 一个业务任务可能包含多次尝试；任何一次用量未知（例如超时），任务费用就是未知，不能记为 0。
     *
     * @param list<array{input: int, cached_input: int, output: int}|null> $attempts null 表示该次用量未知
     */
    public static function estimateTask(array $attempts, array $pricePerMillion): ?float
    {
        $total = 0.0;
        foreach ($attempts as $usage) {
            if ($usage === null) {
                return null;
            }
            $total += self::estimate($usage['input'], $usage['cached_input'], $usage['output'], $pricePerMillion);
        }

        return $total;
    }
}
