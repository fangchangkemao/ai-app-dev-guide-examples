<?php

namespace App\Capstone;

use App\Agent\AgentRunner;
use App\Exceptions\StructuredOutputException;
use App\Http\Controllers\Controller;
use App\Jobs\AdvanceAfterSalesRun;
use App\Models\AgentRun;
use App\Models\AgentStep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 10-9 AI Agent 实战：售后 Agent。循环、上限、确认、计划、记忆全是第 7 章的 AgentRunner，
 * 这里只换了工具清单（AppServiceProvider 的 capstone.agent）：购买记录、退款、订单状态、建工单、记偏好。
 *
 * 运行存在第 7 章的 agent_runs 里，capstone_agent_runs 记下哪些属于这里。
 * 每次运行都先做计划（7-4）：工具多了以后，计划里没有的工具这次运行用不了。
 */
final class AfterSalesController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(['message' => ['required', 'string', 'max:2000']]);

        try {
            $run = $this->runner()->startWithPlan($request->user(), $validated['message']);
        } catch (StructuredOutputException $e) {
            return response()->json(['message' => '没能生成可用的计划', 'errors' => $e->errors], 422);
        }
        DB::table('capstone_agent_runs')->insert(['agent_run_id' => $run->id]);
        AdvanceAfterSalesRun::dispatch($run->id);

        return $this->view($run->refresh(), 202);
    }

    public function show(Request $request, AgentRun $run): JsonResponse
    {
        $this->authorizeRun($request, $run);

        return $this->view($run);
    }

    public function confirm(Request $request, AgentRun $run): JsonResponse
    {
        $this->authorizeRun($request, $run);
        $validated = $request->validate(['approve' => ['required', 'boolean']]);
        abort_unless($run->status === AgentRun::WAITING, 409);

        $this->runner()->confirm($run, (bool) $validated['approve']);
        AdvanceAfterSalesRun::dispatch($run->id);

        return $this->view($run->refresh());
    }

    private function runner(): AgentRunner
    {
        return app('capstone.agent');
    }

    /** 只有发起人能看、能确认，并且只认从这里发起的运行。 */
    private function authorizeRun(Request $request, AgentRun $run): void
    {
        abort_unless($run->user_id === $request->user()->id
            && DB::table('capstone_agent_runs')->where('agent_run_id', $run->id)->exists(), 404);
    }

    private function view(AgentRun $run, int $status = 200): JsonResponse
    {
        return response()->json([
            'id' => $run->id,
            'status' => $run->status,
            'stop_reason' => $run->stop_reason,
            'answer' => $run->answer,
            'plan' => $run->plan,
            'pending' => $run->pending_call === null ? null
                : ['tool' => $run->pending_call['name'], 'summary' => $run->pending_call['summary']],
            'usage' => ['model_calls' => $run->model_calls, 'cost_usd' => $run->cost_usd],
            // 轨迹：每一步做了什么。detail 是第 7 章落库的内容（工具名、是否成功、费用），没有对话原文
            'trace' => $run->steps()->get()->map(fn (AgentStep $s): array => ['type' => $s->type, 'name' => $s->name, 'detail' => $s->detail])->all(),
        ], $status);
    }
}
