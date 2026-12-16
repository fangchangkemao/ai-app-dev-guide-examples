<?php

namespace App\Jobs;

use App\Agent\AgentRunner;
use App\Models\AgentRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * 第 7 章 AI Agent：在队列里推进一次运行。
 *
 * 任务里只带运行的 ID，状态都在数据库。任务中途失败（上游超时、进程被杀），
 * 队列重试时 advance() 从已保存的位置继续，不会把做过的步骤再做一遍。
 */
final class AdvanceAgentRun implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(public readonly int $runId)
    {
    }

    /** 同一次运行同一时刻只允许一个任务在推进。 */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("agent-run-{$this->runId}"))->releaseAfter(10)->expireAfter(300)];
    }

    public function handle(AgentRunner $runner): void
    {
        $run = AgentRun::query()->find($this->runId);
        if ($run !== null) {
            $runner->advance($run);
        }
    }
}
