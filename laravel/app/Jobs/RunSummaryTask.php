<?php

namespace App\Jobs;

use App\Ai\AiTask;
use App\Ai\AiUnavailable;
use App\Ai\ModelGateway;
use App\Models\SummaryTask;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 9-2 异步处理：在队列里生成帖子摘要。
 *
 * 与第 7 章的 AdvanceAgentRun 一样，任务里只带 ID，状态都在数据库。
 * Prompt 用 3-5 的 buildSummaryPrompt()，结果检查用 3-2 的 fitsCard()，请求经过第 9 章的调用层。
 * 队列层不再重试（$tries = 1）：对上游的重试已经在调用层里做了（9-3）。
 */
final class RunSummaryTask implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $taskId)
    {
    }

    public function handle(ModelGateway $gateway): void
    {
        $task = SummaryTask::query()->find($this->taskId);
        if ($task === null || $task->status !== SummaryTask::QUEUED) {
            return; // 已经处理过或正在处理：同一个任务被投递两次时不重复请求模型
        }
        $task->update(['status' => SummaryTask::RUNNING]);

        $prompt = buildSummaryPrompt($task->body, $task->updates);
        try {
            $result = $gateway->run(new AiTask(
                name: 'thread-summary',
                promptVersion: $prompt['version'],
                instructions: $prompt['instructions'],
                input: $prompt['input'],
                cacheScope: 'public', // 材料是公开帖子的首帖和楼主补充（3-4 的选材规则），所有人共用
                check: static fn (string $text): bool => fitsCard($text, (int) config('services.summary.max_chars', 60)),
                sources: ['summary_task:'.$task->id],
            ), $task->user_id);
        } catch (AiUnavailable $e) {
            $task->update(['status' => SummaryTask::FAILED, 'error' => $e->reason]);

            return;
        }

        // 没通过格式检查的摘要不展示，列表回退到只显示标题（3-6）
        $task->update(['status' => SummaryTask::DONE, 'source' => $result->source,
            'summary' => $result->passedCheck === false ? null : $result->text]);
    }

    /** 任务本身抛了异常（代码错误、数据库故障）：标成失败，让查询接口能看到，名额也放出来。 */
    public function failed(?Throwable $error): void
    {
        SummaryTask::query()->whereKey($this->taskId)->update(['status' => SummaryTask::FAILED, 'error' => 'job_failed']);
    }
}
