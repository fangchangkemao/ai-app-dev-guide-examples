<?php

namespace App\Http\Controllers;

use App\Exceptions\StructuredOutputException;
use App\Services\KbAnswerer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class KbAnswerController extends Controller
{
    public function __invoke(Request $request, KbAnswerer $answerer)
    {
        $validated = $request->validate(['question' => ['required', 'string', 'max:2000']]);

        try {
            // 能检索哪些受众的资料由登录用户决定
            return response()->json($answerer->answer($validated['question'], $request->user()));
        } catch (StructuredOutputException $error) {
            Log::warning('ai.kb.rejected', ['reason' => $error->reason, 'errors' => $error->errors]);
        } catch (Throwable $error) {
            Log::warning('ai.kb.failed', ['exception_type' => get_class($error)]);
        }

        return response()->json(['error' => '暂时无法回答，请稍后重试。'], 502);
    }
}
