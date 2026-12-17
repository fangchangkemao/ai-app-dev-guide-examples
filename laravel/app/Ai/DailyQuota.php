<?php

namespace App\Ai;

use App\Models\AiCall;

/**
 * 9-10 成本管理：每日额度，按调用记录表（9-5）现算，没有另外的计数器。
 *
 * 两道上限，任何一道到了当天就不再请求模型：
 * - 每个用户、每个任务一天最多请求几次模型（缓存命中、被额度拦下的不算）；
 * - 每个用户一天的估算费用。费用未知的调用不在这个合计里，所以这道上限只对配了单价、且没有重试的调用有效。
 * 「一天」按应用时区的自然日。先查后发，没有加锁：同一个用户同时发出的几个请求可能一起通过检查。
 */
final class DailyQuota
{
    /** @return string|null 超了哪一道：calls、cost；没超为 null */
    public function exceeded(int $userId, string $task): ?string
    {
        $today = AiCall::query()->where('user_id', $userId)->where('created_at', '>=', now()->startOfDay())
            ->whereIn('status', [AiCall::OK, AiCall::FAILED, AiCall::BLOCKED]);

        $limits = (array) config('services.ai.daily_calls');
        $limit = $limits[$task] ?? $limits['*'] ?? null;
        if ($limit !== null && (clone $today)->where('task', $task)->count() >= (int) $limit) {
            return 'calls';
        }

        $costLimit = config('services.ai.daily_cost_usd');
        if (is_numeric($costLimit) && (float) $today->sum('cost_usd') >= (float) $costLimit) {
            return 'cost';
        }

        return null;
    }
}
