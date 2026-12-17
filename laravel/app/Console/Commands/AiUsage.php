<?php

namespace App\Console\Commands;

use App\Models\AiCall;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** 9-10 成本管理：php artisan ai:usage --date=2026-12-17。只读调用记录表，不请求模型。 */
final class AiUsage extends Command
{
    protected $signature = 'ai:usage {--date= : 日期（Y-m-d），默认今天} {--json : 输出 JSON}';

    protected $description = '按用户和任务汇总一天的模型调用：次数、Token、估算费用';

    public function handle(): int
    {
        $day = Carbon::parse($this->option('date') ?: now()->toDateString())->startOfDay();
        $rows = self::report($day);

        if ($this->option('json')) {
            $this->line(json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $this->table(array_keys($rows[0] ?? ['（当天没有调用记录）' => '']), $rows);
        }

        return self::SUCCESS;
    }

    /**
     * @return list<array{user_id: int, task: string, model_calls: int, cache_hits: int, over_quota: int, input_tokens: int, output_tokens: int, cost_usd: float, cost_unknown_calls: int}>
     */
    public static function report(Carbon $day): array
    {
        $modelCalls = [AiCall::OK, AiCall::FAILED, AiCall::BLOCKED];

        return AiCall::query()->whereBetween('created_at', [$day, $day->copy()->endOfDay()])->get()
            ->groupBy(static fn (AiCall $call): string => $call->user_id.'|'.$call->task)
            ->map(static fn ($calls): array => [
                'user_id' => $calls->first()->user_id,
                'task' => $calls->first()->task,
                'model_calls' => $calls->whereIn('status', $modelCalls)->count(),
                'cache_hits' => $calls->where('status', AiCall::CACHE)->count(),
                'over_quota' => $calls->where('status', AiCall::OVER_QUOTA)->count(),
                'input_tokens' => (int) $calls->sum('input_tokens'),
                'output_tokens' => (int) $calls->sum('output_tokens'),
                // 合计只含费用已知的调用；未知的有几次单列一栏，不当成 0（2-6）
                'cost_usd' => round((float) $calls->sum('cost_usd'), 6),
                'cost_unknown_calls' => $calls->whereIn('status', $modelCalls)->whereNull('cost_usd')->count(),
            ])->sortKeys()->values()->all();
    }
}
