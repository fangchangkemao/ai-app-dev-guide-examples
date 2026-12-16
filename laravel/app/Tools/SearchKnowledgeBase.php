<?php

namespace App\Tools;

use App\Models\User;
use App\Rag\KbRetriever;
use App\Rag\Retriever;

/**
 * 7-7：把第 6 章的检索包成工具。能看到哪些受众的片段由登录用户决定——
 * 不管这次调用隔了几层 Agent，查询里的过滤条件都来自会话。
 */
final class SearchKnowledgeBase implements Tool
{
    public function __construct(private readonly Retriever $retriever)
    {
    }

    public function name(): string
    {
        return 'search_knowledge_base';
    }

    public function description(): string
    {
        return '在课程社区的知识库里查找与问题相关的片段（安装说明、退款与发票规则等）。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => ['query' => ['type' => 'string', 'description' => '要查找的问题或关键词']],
            'required' => ['query'],
            'additionalProperties' => false,
        ];
    }

    public function handle(array $arguments, User $user): array
    {
        $query = $arguments['query'];
        if (!is_string($query) || trim($query) === '' || mb_strlen($query) > 300) {
            return ['error' => 'query 为空或过长'];
        }

        $results = $this->retriever->search($query, KbRetriever::audiencesFor($user), 3, (float) config('services.rag.min_score'));

        return ['passages' => array_map(static fn (array $result): array => [
            'document' => $result['chunk']->document,
            'heading' => $result['chunk']->heading,
            'content' => $result['chunk']->content,
        ], $results)];
    }
}
