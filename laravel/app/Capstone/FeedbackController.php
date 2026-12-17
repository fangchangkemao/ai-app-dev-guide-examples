<?php

namespace App\Capstone;

use App\Ai\AiUnavailable;
use App\Exceptions\StructuredOutputException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** 10-3：POST /ai/feedback/analyze。 */
final class FeedbackController extends Controller
{
    public function __invoke(Request $request, FeedbackAnalyzer $analyzer): JsonResponse
    {
        $validated = $request->validate([
            'feedback' => ['required', 'array', 'min:1', 'max:20'],
            'feedback.*' => ['required', 'string', 'max:1000'],
        ]);

        try {
            return response()->json($analyzer->analyze($validated['feedback'], $request->user()->id));
        } catch (StructuredOutputException $e) {
            Log::warning('ai.feedback.rejected', ['reason' => $e->reason, 'error_count' => count($e->errors)]);
        } catch (AiUnavailable $e) {
            Log::warning('ai.feedback.failed', ['reason' => $e->reason]);
        }

        return response()->json(['error' => '暂时无法分析这批反馈，请稍后重试。'], 502);
    }
}
