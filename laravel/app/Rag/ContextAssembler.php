<?php

namespace App\Rag;

use App\Models\KbChunk;
use App\Support\ContextBudget;

/**
 * 第 6 章 RAG：把检索结果装进上下文，受 1-2 的预算约束。
 *
 * 按相关度从高到低装，装不下的片段跳过；每个装进去的片段得到一个编号，
 * 模型的引用只能用这些编号。
 */
final class ContextAssembler
{
    public function __construct(private readonly TokenCounter $counter)
    {
    }

    /**
     * @param list<array{chunk: KbChunk, score: float}> $results
     * @param array<string, int> $fixedTokens 资料以外各项的 Token 数（instructions、history、tools、output_reserve）
     * @return array{sources: array<int, KbChunk>, text: string, tokens: int}
     */
    public function assemble(array $results, ContextBudget $budget, array $fixedTokens): array
    {
        $sources = [];
        $blocks = [];
        $tokens = 0;

        foreach ($results as $result) {
            $number = count($sources) + 1;
            $block = self::block($number, $result['chunk']);
            $cost = $this->counter->count($block."\n\n");
            if (!$budget->fits($fixedTokens + ['materials' => $tokens + $cost])) {
                continue; // 这一片装不下，后面更短的也许还装得下
            }
            $sources[$number] = $result['chunk'];
            $blocks[] = $block;
            $tokens += $cost;
        }

        return ['sources' => $sources, 'text' => implode("\n\n", $blocks), 'tokens' => $tokens];
    }

    public static function block(int $number, KbChunk $chunk): string
    {
        // heading 是片段所在的 Markdown 标题路径；片段在第一个标题之前时它为空，退回文档标题
        $where = $chunk->heading !== '' ? $chunk->heading : $chunk->title;

        return "[{$number}] {$where}\n{$chunk->content}";
    }
}
