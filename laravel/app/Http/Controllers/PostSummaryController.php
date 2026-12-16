<?php

namespace App\Http\Controllers;

use App\Services\RetryingPostSummary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PostSummaryController extends Controller
{
    public function __invoke(Request $request, RetryingPostSummary $summary)
    {
        $validated = $request->validate(['post' => ['required', 'string', 'max:10000']]);

        try {
            $result = $summary->summarize($validated['post']);
            Log::info('ai.summary.completed', [
                'response_id' => $result['response_id'],
                'request_id' => $result['request_id'],
                'model' => $result['model'],
                'usage' => $result['usage'],
                'elapsed_ms' => $result['elapsed_ms'],
            ]);

            return response()->json(['text' => $result['text']]);
        } catch (Throwable $error) {
            // 示例不记录异常正文，以免连带记录帖子或上游响应。
            Log::warning('ai.summary.failed', ['exception_type' => get_class($error)]);

            return response()->json(['error' => '摘要暂时无法生成，请稍后重试。'], 502);
        }
    }
}
