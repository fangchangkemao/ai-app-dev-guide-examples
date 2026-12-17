<?php

namespace App\Jobs;

use App\Models\AgentRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * 10-9：在队列里推进售后 Agent 的一次运行。写法与第 7 章的 AdvanceAgentRun 相同，
 * 区别只是用 capstone.agent 这个 AgentRunner（工具清单不同）。
 */
final class AdvanceAfterSalesRun implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(public readonly int $runId)
    {
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping("agent-run-{$this->runId}"))->releaseAfter(10)->expireAfter(300)];
    }

    public function handle(): void
    {
        $run = AgentRun::query()->find($this->runId);
        if ($run !== null) {
            app('capstone.agent')->advance($run);
        }
    }
}
