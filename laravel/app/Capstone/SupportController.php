<?php

namespace App\Capstone;

use App\Ai\AiUnavailable;
use App\Exceptions\StructuredOutputException;
use App\Http\Controllers\Controller;
use App\Models\Chat;
use App\Models\SupportTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** 10-6 客服问答；10-7 工单草稿与确认。 */
final class SupportController extends Controller
{
    /** 10-6：POST /ai/desk/ask */
    public function ask(Request $request, SupportDesk $desk): JsonResponse
    {
        $validated = $request->validate(['question' => ['required', 'string', 'max:1000']]);

        return response()->json($desk->answer($validated['question'], $request->user()));
    }

    /** 10-7：POST /ai/chats/{chat}/ticket-draft */
    public function draft(Request $request, Chat $chat, TicketDrafter $drafter): JsonResponse
    {
        abort_unless($chat->user_id === $request->user()->id, 404);

        try {
            return $this->view($drafter->draft($chat), 201);
        } catch (StructuredOutputException $e) {
            Log::warning('ai.ticket-draft.rejected', ['reason' => $e->reason, 'error_count' => count($e->errors)]);
        } catch (AiUnavailable $e) {
            Log::warning('ai.ticket-draft.failed', ['reason' => $e->reason]);
        }

        return response()->json(['error' => '暂时无法生成工单草稿，可以直接手动填写。'], 502);
    }

    /** 10-7：POST /ai/tickets/{ticket}/confirm。人可以先改标题和内容再确认；这一步不请求模型。 */
    public function confirm(Request $request, SupportTicket $ticket): JsonResponse
    {
        abort_unless($ticket->user_id === $request->user()->id, 404);
        $validated = $request->validate([
            'approve' => ['required', 'boolean'],
            'title' => ['sometimes', 'string', 'max:60'],
            'body' => ['sometimes', 'string', 'max:500'],
        ]);
        abort_unless($ticket->status === SupportTicket::DRAFT, 409);

        $ticket->update($validated['approve']
            ? ['status' => SupportTicket::OPEN] + array_intersect_key($validated, ['title' => 1, 'body' => 1])
            : ['status' => SupportTicket::DISCARDED]);

        return $this->view($ticket);
    }

    private function view(SupportTicket $ticket, int $status = 200): JsonResponse
    {
        return response()->json($ticket->only(['id', 'status', 'source', 'category', 'title', 'body', 'order_no']), $status);
    }
}
