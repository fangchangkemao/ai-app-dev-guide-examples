<?php

namespace App\Capstone;

use App\Models\User;
use App\Tools\SearchKnowledgeBase;
use App\Tools\Tool;

/**
 * 10-6：包一层 7-7 的 SearchKnowledgeBase。区别只有一处：一个片段都没找到时返回 error，
 * 这样「知识库里没有」会作为一次失败的工具调用留在轨迹里，SupportDesk 据此转人工。
 */
final class KbSearchOrNothing implements Tool
{
    public const NOTHING = '知识库里没有找到相关资料';

    public function __construct(private readonly SearchKnowledgeBase $search)
    {
    }

    public function name(): string
    {
        return $this->search->name();
    }

    public function description(): string
    {
        return $this->search->description();
    }

    public function parameters(): array
    {
        return $this->search->parameters();
    }

    public function handle(array $arguments, User $user): array
    {
        $result = $this->search->handle($arguments, $user);

        return ($result['passages'] ?? null) === [] ? ['error' => self::NOTHING] : $result;
    }
}
