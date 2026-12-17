<?php

namespace App\Capstone;

use App\Rag\TokenCounter;
use App\Support\ContextBudget;

/**
 * 10-2：把历史轮次裁到预算以内。用的是 1-2 的 ContextBudget 和第 6 章的 TokenCounter。
 *
 * 从最近一轮往前装，装不下就停：留下的是连续的最近几轮，不会跳着留。
 */
final class ChatHistory
{
    public function __construct(private readonly TokenCounter $counter)
    {
    }

    /**
     * @param list<array{user: string, assistant: string}> $turns 已完成的历史轮次，从早到晚
     * @param array<string, int> $fixedTokens 历史以外各项的 Token 数（instructions、output_reserve）
     * @return list<array{role: string, content: string}>|null 发给模型的 input；连这一句新消息都装不下时为 null
     */
    public function fit(array $turns, string $newMessage, ContextBudget $budget, array $fixedTokens): ?array
    {
        $used = $this->counter->count($newMessage);
        if (! $budget->fits($fixedTokens + ['history' => $used])) {
            return null;
        }

        $kept = [];
        foreach (array_reverse($turns) as $turn) {
            $cost = $this->counter->count($turn['user']) + $this->counter->count($turn['assistant']);
            if (! $budget->fits($fixedTokens + ['history' => $used + $cost])) {
                break;
            }
            $used += $cost;
            array_unshift($kept, ['role' => 'user', 'content' => $turn['user']], ['role' => 'assistant', 'content' => $turn['assistant']]);
        }

        return [...$kept, ['role' => 'user', 'content' => $newMessage]];
    }
}
