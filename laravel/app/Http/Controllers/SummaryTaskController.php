<?php

namespace App\Http\Controllers;

use App\Jobs\RunSummaryTask;
use App\Models\SummaryTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 9-2 异步处理：提交摘要任务（立即返回 202 和任务 ID）、查询状态。 */
final class SummaryTaskController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:10000'],
            'updates' => ['sometimes', 'array', 'max:20'],
            'updates.*' => ['string', 'max:2000'],
        ]);

        // 按用户的并发上限：还在排队或执行的任务达到上限就拒绝。
        // 先数后建，没有加锁：同一个用户同时提交的几个请求可能一起通过。
        $active = SummaryTask::query()->where('user_id', $request->user()->id)
            ->whereIn('status', [SummaryTask::QUEUED, SummaryTask::RUNNING])
            ->where('created_at', '>=', now()->subMinutes((int) config('services.ai.task_stale_minutes')))
            ->count();
        if ($active >= (int) config('services.ai.max_active_tasks')) {
            return response()->json(['error' => '还有摘要任务没有完成，请稍后再提交。'], 429);
        }

        $task = SummaryTask::query()->create(['user_id' => $request->user()->id, 'status' => SummaryTask::QUEUED,
            'body' => $validated['body'], 'updates' => $validated['updates'] ?? []]);
        RunSummaryTask::dispatch($task->id);

        return $this->view($task->refresh(), 202);
    }

    public function show(Request $request, SummaryTask $task): JsonResponse
    {
        abort_unless($task->user_id === $request->user()->id, 404);

        return $this->view($task);
    }

    private function view(SummaryTask $task, int $status = 200): JsonResponse
    {
        return response()->json(['id' => $task->id, 'status' => $task->status, 'summary' => $task->summary,
            'source' => $task->source, 'error' => $task->error], $status);
    }
}
