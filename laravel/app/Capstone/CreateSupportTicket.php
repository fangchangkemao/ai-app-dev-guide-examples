<?php

namespace App\Capstone;

use App\Agent\RequiresConfirmation;
use App\Models\SupportTicket;
use App\Models\User;
use App\Tools\Tool;

/**
 * 10-9：为当前登录用户建一张客服工单。有副作用，所以实现 RequiresConfirmation——
 * Agent 在人确认之前不会执行它（第 7 章的规则）。
 */
final class CreateSupportTicket implements RequiresConfirmation, Tool
{
    public function name(): string
    {
        return 'create_support_ticket';
    }

    public function description(): string
    {
        return '为当前登录用户创建一张客服工单，交给人工处理。会写入数据，执行前需要用户本人确认。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string', 'description' => '一句话标题，不超过 60 字'],
                'summary' => ['type' => 'string', 'description' => '发生了什么、用户想要什么，照用户的原话概括，不超过 500 字'],
            ],
            'required' => ['title', 'summary'],
            'additionalProperties' => false,
        ];
    }

    public function precheck(array $arguments, User $user): ?array
    {
        $error = self::problem($arguments);

        return $error === null ? null : ['error' => $error];
    }

    public function summary(array $arguments): string
    {
        return "创建客服工单「{$arguments['title']}」：{$arguments['summary']}";
    }

    public function handle(array $arguments, User $user): array
    {
        $error = self::problem($arguments);
        if ($error !== null) {
            return ['error' => $error];
        }
        $ticket = SupportTicket::query()->create(['user_id' => $user->id, 'status' => SupportTicket::OPEN, 'source' => 'agent',
            'title' => $arguments['title'], 'body' => $arguments['summary']]);

        return ['ticket_id' => $ticket->id, 'status' => $ticket->status];
    }

    private static function problem(array $arguments): ?string
    {
        if (! is_string($arguments['title']) || trim($arguments['title']) === '' || mb_strlen($arguments['title']) > 60) {
            return 'title 需要 1 到 60 个字';
        }
        if (! is_string($arguments['summary']) || trim($arguments['summary']) === '' || mb_strlen($arguments['summary']) > 500) {
            return 'summary 需要 1 到 500 个字';
        }

        return null;
    }
}
