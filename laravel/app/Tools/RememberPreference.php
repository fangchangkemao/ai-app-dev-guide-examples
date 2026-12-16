<?php

namespace App\Tools;

use App\Agent\MemoryStore;
use App\Models\User;

/**
 * 7-5 Memory：让模型把「以后还用得上」的用户信息记下来。
 * 记到谁名下由会话决定；能记多长、记多少条由 MemoryStore 决定。
 */
final class RememberPreference implements Tool
{
    public function __construct(private readonly MemoryStore $memories)
    {
    }

    public function name(): string
    {
        return 'remember_preference';
    }

    public function description(): string
    {
        return '记下当前用户明确说过、以后的对话还用得上的偏好或背景（例如常用的开发环境）。不要记录密码、密钥、证件号和支付信息。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'key' => ['type' => 'string', 'description' => '小写字母、数字、下划线，例如 dev_environment；同一个 key 会覆盖旧内容'],
                'content' => ['type' => 'string', 'description' => '一句话，不超过 200 字'],
            ],
            'required' => ['key', 'content'],
            'additionalProperties' => false,
        ];
    }

    public function handle(array $arguments, User $user): array
    {
        if (!is_string($arguments['key']) || !is_string($arguments['content'])) {
            return ['error' => 'key 和 content 必须是字符串'];
        }

        return $this->memories->remember($user, $arguments['key'], $arguments['content']);
    }
}
