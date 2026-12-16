<?php

namespace App\Services;

use App\Support\ResponseText;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 3-5「Prompt 模板化」的「把模板接回应用」：发帖入口和后台任务都调用这里，共用同一个模板。
 *
 * 文章只描述了做法，没有给出这个类。本仓库的实现：
 * - instructions / input 来自 buildSummaryPrompt()，version 写进日志；
 * - 缓存键包含模板版本和材料内容，楼主补充后不会继续读到旧摘要；
 * - 输出没通过 fitsCard()（3-2）时返回 null，由列表回退到只显示标题（3-6）。
 */
final class ThreadSummary
{
    public function __construct(private readonly OpenAiResponses $client)
    {
    }

    /** @param list<string> $updates 已按 3-4 的规则筛选、排序的楼主补充 */
    public function summarize(string $body, array $updates = []): ?string
    {
        $prompt = buildSummaryPrompt($body, $updates); // 空白首帖在这里被拦住，不会发请求
        $key = 'ai.thread-summary.'.hash('sha256', $prompt['version']."\n".$prompt['input']);

        return Cache::remember($key, now()->addDay(), function () use ($prompt): ?string {
            $data = $this->client->create([
                'model' => $this->client->model(),
                'instructions' => $prompt['instructions'],
                'input' => $prompt['input'],
                'max_output_tokens' => 2048,
                'store' => false,
            ]);
            $text = trim(ResponseText::extract($data));
            $fits = fitsCard($text, (int) config('services.summary.max_chars', 60));

            Log::info('ai.thread-summary.completed', [
                'prompt_version' => $prompt['version'],
                'response_id' => $data['id'] ?? null,
                'usage' => $data['usage'] ?? null,
                'fits_card' => $fits,
            ]);

            return $fits ? $text : null;
        });
    }
}
