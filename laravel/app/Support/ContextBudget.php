<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * 1-2「LLM 是如何工作的」：指令 + 历史 + 资料 + 工具相关内容 + 输出预留 ≤ 可用预算。
 *
 * 这是应用设计时的预算模型，不是计费公式。各项 Token 数由调用方用所选模型的
 * 计数方式得到；这里不用字符串长度估算，也不内置任何模型的上限。
 */
final class ContextBudget
{
    public const PARTS = ['instructions', 'history', 'materials', 'tools', 'output_reserve'];

    public function __construct(private readonly int $limit)
    {
        if ($limit <= 0) {
            throw new InvalidArgumentException('可用预算必须大于 0');
        }
    }

    /** @param array<string, int> $tokens 各部分 Token 数，缺省的部分按 0 计 */
    public function used(array $tokens): int
    {
        $total = 0;
        foreach ($tokens as $part => $count) {
            if (!in_array($part, self::PARTS, true)) {
                throw new InvalidArgumentException("未知的预算项：{$part}");
            }
            if (!is_int($count) || $count < 0) {
                throw new InvalidArgumentException("{$part} 必须是非负整数");
            }
            $total += $count;
        }

        return $total;
    }

    public function fits(array $tokens): bool
    {
        return $this->used($tokens) <= $this->limit;
    }

    /** 还剩多少可以分给资料；为负表示已经超出，需要先裁剪。 */
    public function remaining(array $tokens): int
    {
        return $this->limit - $this->used($tokens);
    }
}
