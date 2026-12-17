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
                // 余额、花费上限、用量上限类的 429 不重试，只重试短时限流
                return $e->response->json('error.type') !== 'insufficient_quota'
                    && ! in_array($e->response->json('error.code'), [
                        'credit_balance_exhausted', 'organization_spend_limit_exceeded', 'project_spend_limit_exceeded',
                        'api_key_spend_limit_exceeded', 'organization_usage_limit_exceeded',
                    ], true);
            }

            return in_array($status, [500, 503], true);
        },
    )
    ->post('https://api.openai.com/v1/responses', $payload);
