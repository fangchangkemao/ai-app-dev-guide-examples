<?php

namespace App\Http\Controllers;

use App\Services\CourseAssistant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CourseAssistantController extends Controller
{
    public function __invoke(Request $request, CourseAssistant $assistant)
    {
        $validated = $request->validate(['question' => ['required', 'string', 'max:2000']]);

        try {
            // 用户身份来自登录会话，不接受请求体或模型提供的用户 ID
            $result = $assistant->answer($validated['question'], $request->user());
            Log::info('ai.assistant.completed', ['rounds' => $result['rounds'], 'tool_calls' => $result['tool_calls']]);

            return response()->json(['text' => $result['text']]);
        } catch (Throwable $error) {
            Log::warning('ai.assistant.failed', ['exception_type' => get_class($error)]);

            return response()->json(['error' => '暂时无法回答，请稍后重试。'], 502);
        }
    }
}
