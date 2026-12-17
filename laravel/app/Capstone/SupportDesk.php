<?php

namespace App\Capstone;

use App\Agent\Team\Coordinator;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 10-6 AI 客服：知识库问答 + 订单查询 + 转人工。
 *
 * 问答部分是 7-7 的 Coordinator，带知识库、订单两个只读专员（装配在 AppServiceProvider 的 capstone.support）。
 * 转不转人工由这里的代码按轨迹决定，不问模型：
 * - 协调者没有给出回复（到上限、响应未完成、抛异常）；
 * - 有工具调用失败（包括知识库里没找到资料）。
 * 转人工时建一张工单，用固定的话告诉用户，不展示模型那段可能是硬答的回复。
 */
final class SupportDesk
{
    public const HANDOFF_TEXT = '这个问题我没有可靠的依据回答，已为你转人工，工单号 %d。';

    public function __construct(private readonly Coordinator $coordinator)
    {
    }

    /** @return array{text: string, handoff: bool, ticket_id: ?int, grounded: bool} */
    public function answer(string $question, User $user): array
    {
        try {
            $result = $this->coordinator->answer($question, $user);
        } catch (Throwable $e) {
            Log::warning('ai.support.failed', ['exception_type' => get_class($e)]);
            $result = ['status' => 'stopped', 'text' => null, 'trace' => []];
        }

        $tools = array_values(array_filter($result['trace'], static fn (array $t): bool => $t['type'] === 'tool'));
        $failed = array_filter($tools, static fn (array $t): bool => ! $t['ok']) !== [];

        if ($result['status'] !== 'completed' || $failed) {
            $ticket = SupportTicket::query()->create(['user_id' => $user->id, 'status' => SupportTicket::OPEN, 'source' => 'handoff',
                'title' => '客服转人工', 'body' => $question]);
            Log::info('ai.support.handoff', ['ticket' => $ticket->id, 'status' => $result['status'], 'tool_failed' => $failed]);

            return ['text' => sprintf(self::HANDOFF_TEXT, $ticket->id), 'handoff' => true, 'ticket_id' => $ticket->id, 'grounded' => false];
        }

        // grounded：这段回复之前至少成功查过一次。为 false 时是协调者没问专员直接回的（例如寒暄）
        return ['text' => $result['text'], 'handoff' => false, 'ticket_id' => null, 'grounded' => $tools !== []];
    }
}
