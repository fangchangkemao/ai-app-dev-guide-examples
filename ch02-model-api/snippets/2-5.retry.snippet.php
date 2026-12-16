use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

// $key 和 $payload 的准备方式同上一节的 PostSummary 服务
$response = Http::withToken($key)
    ->acceptJson()
    ->connectTimeout(5)
    ->timeout(90)
    ->retry(
        3, // 最多尝试 3 次，包括第一次
        fn (int $attempt) => random_int(0, 500 * 2 ** $attempt), // 指数退避 + 随机抖动（毫秒）
        function (\Throwable $e, PendingRequest $request): bool {
            if (! $e instanceof RequestException) {
                return false; // 连接失败或读取超时：不自动重试
            }
            $status = $e->response->status();
            if ($status === 429) {
                // 额度不足等待也没用，只重试短时限流
                return $e->response->json('error.code') !== 'insufficient_quota';
            }

            return in_array($status, [500, 502, 503], true);
        },
    )
    ->post('https://api.openai.com/v1/responses', $payload);
