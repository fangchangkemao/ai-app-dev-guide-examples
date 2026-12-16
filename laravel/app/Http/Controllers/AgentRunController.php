<?php

namespace App\Http\Controllers;

use App\Agent\AgentRunner;
use App\Jobs\AdvanceAgentRun;
use App\Models\AgentRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 第 7 章 AI Agent：发起运行、查看进度、确认或拒绝有副作用的操作。 */
final class AgentRunController extends Controller
{
    public function store(Request $request, AgentRunner $runner): JsonResponse
    {
        $validated = $request->validate(['message' => ['required', 'string', 'max:2000']]);

        $run = $runner->start($request->user(), $validated['message']);
        AdvanceAgentRun::dispatch($run->id);

        return $this->view($run->refresh(), 202);
    }

    public function show(Request $request, AgentRun $run): JsonResponse
    {
        abort_unless($run->user_id === $request->user()->id, 404);

        return $this->view($run);
    }

    public function confirm(Request $request, AgentRun $run, AgentRunner $runner): JsonResponse
    {
        // 只有发起人能确认自己这次运行里的操作
        abort_unless($run->user_id === $request->user()->id, 404);
        $validated = $request->validate(['approve' => ['required', 'boolean']]);
        abort_unless($run->status === AgentRun::WAITING, 409);

        $runner->confirm($run, (bool) $validated['approve']);
        AdvanceAgentRun::dispatch($run->id);

        return $this->view($run->refresh());
    }

    private function view(AgentRun $run, int $status = 200): JsonResponse
    {
        return response()->json([
            'id' => $run->id,
            'status' => $run->status,
            'stop_reason' => $run->stop_reason,
            'answer' => $run->answer,
            // 给人看的是应用生成的说明，不是模型的原始参数
            'pending' => $run->pending_call === null ? null
                : ['tool' => $run->pending_call['name'], 'summary' => $run->pending_call['summary']],
            'steps' => $run->events(),
        ], $status);
    }
}
