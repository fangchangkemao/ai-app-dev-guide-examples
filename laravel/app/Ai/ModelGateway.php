<?php

namespace App\Ai;

use App\Models\AiCall;
use App\Services\OpenAiResponses;
use App\Support\ResponseText;
use App\Support\UsageCost;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * 9-1 应用架构：统一的调用层。业务代码交来一个 AiTask，拿回一个 AiResult，不直接碰 HTTP。
 *
 * 一次 run() 依次做：查缓存（9-4）→ 主模型，失败后备用模型（9-9），每个模型上按 9-3 重试，
 * 全程一个总截止时间 → 任务自带的结果检查 → 写调用记录（9-5）。
 * 发请求仍用第 4 章起的 OpenAiResponses。
 */
final class ModelGateway
{
    public function __construct(
        private readonly OpenAiResponses $client,
        private readonly RetryingCaller $caller,
        private readonly ResultCache $cache,
    ) {
    }

    /** @throws AiUnavailable 没有结果，任务也没有提供降级结果 */
    public function run(AiTask $task, int $userId): AiResult
    {
        $started = microtime(true);
        $inputHash = hash('sha256', $task->input);
        $row = ['user_id' => $userId, 'task' => $task->name, 'prompt_version' => $task->promptVersion, 'input_hash' => $inputHash];
        $primary = $this->client->model();

        // 9-4：只按主模型的键查。备用模型的结果不进缓存，见下
        $cached = $this->cache->get($primary, $task, $inputHash);
        if ($cached !== null) {
            $call = $this->record($row + ['status' => AiCall::CACHE], $started);

            return new AiResult($cached, AiResult::CACHE, null, null, $call->id);
        }

        // 9-9：主模型失败且换模型有意义时，试备用模型；两个模型共用同一个截止时间
        $deadline = Deadline::in($task->deadlineSeconds);
        $fallback = config('services.ai.fallback_model');
        $models = is_string($fallback) && $fallback !== '' && $fallback !== $primary ? [$primary, $fallback] : [$primary];
        $attempts = 0;
        $data = null;
        $error = null;
        foreach ($models as $model) {
            $row['model'] = $model;
            try {
                $result = $this->caller->call([
                    'model' => $model,
                    'instructions' => $task->instructions,
                    'input' => $task->input,
                    'max_output_tokens' => $task->maxOutputTokens,
                    'store' => false,
                ], $task->timeoutSeconds, $deadline);
                $attempts += $result['attempts'];
                $data = $result['data'];
                $error = null;
                break;
            } catch (UpstreamFailed $e) {
                $attempts += $e->attempts;
                $error = $e->reason;
                if (! $e->tryNextModel) {
                    break;
                }
            }
        }
        $row['attempts'] = $attempts;

        if ($data === null) {
            return $this->unavailable($task, $row + ['status' => AiCall::FAILED, 'error_type' => $error], $started);
        }

        // 用量来自成功的那一次响应。之前有失败的尝试时，那几次的用量不知道，费用记为未知（2-6）
        $usage = $this->usage($data['usage'] ?? null);
        $row += $usage ?? [];
        $row['cost_usd'] = $attempts === 1 ? $this->cost($usage) : null;
        $row['response_id'] = is_string($data['id'] ?? null) ? $data['id'] : null;

        try {
            $text = trim(ResponseText::extract($data)); // 未完成、拒答、空文本在这里抛出（2-3）
        } catch (RuntimeException) {
            return $this->unavailable($task, $row + ['status' => AiCall::FAILED, 'error_type' => 'unusable_response'], $started);
        }

        $passed = $task->check === null ? null : (bool) ($task->check)($text);
        // 没通过任务自带检查的结果不缓存；备用模型的结果也不缓存，主模型恢复后不会继续读到它
        if ($passed !== false && $row['model'] === $primary) {
            $this->cache->put($primary, $task, $inputHash, $text);
        }
        $call = $this->record($row + ['status' => AiCall::OK, 'passed_check' => $passed], $started);

        return new AiResult($text, AiResult::MODEL, $row['model'], $passed, $call->id);
    }

    /** 9-9 的最后一级：任务给了降级结果就用它，否则抛异常由业务代码处理。 */
    private function unavailable(AiTask $task, array $row, float $started): AiResult
    {
        $call = $this->record($row + ['degraded' => $task->degrade !== null], $started);
        if ($task->degrade === null) {
            throw new AiUnavailable($row['error_type'] ?? $row['status'], $call->id);
        }

        return new AiResult(($task->degrade)(), AiResult::DEGRADED, null, null, $call->id);
    }

    /** 9-5：一次任务一行记录、一条日志，内容相同。两处都没有输入输出原文。 */
    private function record(array $row, float $started): AiCall
    {
        $call = AiCall::query()->create($row + ['elapsed_ms' => (int) round((microtime(true) - $started) * 1000)]);
        Log::info('ai.call', $call->only(['id', 'user_id', 'task', 'status', 'degraded', 'model', 'prompt_version', 'input_hash',
            'attempts', 'input_tokens', 'cached_input_tokens', 'output_tokens', 'cost_usd', 'elapsed_ms', 'passed_check',
            'response_id', 'error_type']));

        return $call;
    }

    /** @return array{input_tokens: int, cached_input_tokens: int, output_tokens: int}|null */
    private function usage(mixed $usage): ?array
    {
        if (! is_array($usage) || ! is_int($usage['input_tokens'] ?? null) || ! is_int($usage['output_tokens'] ?? null)) {
            return null;
        }

        return [
            'input_tokens' => $usage['input_tokens'],
            'cached_input_tokens' => (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0),
            'output_tokens' => $usage['output_tokens'],
        ];
    }

    /** 单价没配、用量缺失时费用未知。公式是 2-6 的 UsageCost。 */
    private function cost(?array $usage): ?float
    {
        $prices = config('services.ai.price_per_million');
        if ($usage === null || ! is_numeric($prices['input'] ?? null) || ! is_numeric($prices['cached_input'] ?? null)
            || ! is_numeric($prices['output'] ?? null)) {
            return null;
        }

        return UsageCost::estimate($usage['input_tokens'], $usage['cached_input_tokens'], $usage['output_tokens'],
            array_map('floatval', $prices));
    }
}
