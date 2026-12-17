<?php

namespace App\Ai;

use App\Services\OpenAiResponses;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Sleep;

/**
 * 9-3：在一个模型上发请求，按 RetryPolicy 重试，全程不超过 Deadline。
 *
 * 与 2-5 的 RetryingPostSummary 相比多了两件事：等待时间读 Retry-After；
 * 每次请求的超时和每次等待都不超过任务剩余的时间，剩余时间不够就停。
 */
final class RetryingCaller
{
    public function __construct(private readonly OpenAiResponses $client, private readonly RetryPolicy $policy)
    {
    }

    /**
     * @return array{data: array, attempts: int}
     *
     * @throws UpstreamFailed
     */
    public function call(array $payload, int $timeoutSeconds, Deadline $deadline): array
    {
        $max = (int) config('services.ai.max_attempts');

        for ($attempt = 1; ; $attempt++) {
            $remaining = intdiv($deadline->remainingMs(), 1000);
            if ($remaining < 1) {
                throw new UpstreamFailed($attempt - 1, false, UpstreamFailed::DEADLINE);
            }

            try {
                return ['data' => $this->client->create($payload, min($timeoutSeconds, $remaining)), 'attempts' => $attempt];
            } catch (ConnectionException $e) {
                throw new UpstreamFailed($attempt, true, 'timeout', $e);
            } catch (RequestException $e) {
                $reason = 'http_'.$e->response->status();
                if (! $this->policy->retryable($e)) {
                    throw new UpstreamFailed($attempt, false, $reason, $e);
                }
                if ($attempt >= $max) {
                    throw new UpstreamFailed($attempt, true, $reason, $e);
                }
                $delay = $this->policy->delayMs($attempt, $e->response->header('Retry-After') ?: null);
                if ($delay >= $deadline->remainingMs()) {
                    // 等完就没有时间发下一次请求了
                    throw new UpstreamFailed($attempt, false, UpstreamFailed::DEADLINE, $e);
                }
                Sleep::for($delay)->milliseconds();
            }
        }
    }
}
