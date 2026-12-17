<?php

namespace App\Capstone;

use App\Agent\Team\CallBudget;
use App\Agent\Team\Specialist;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 10-4：POST /ai/orders/ask。工具循环用的是 7-7 的 Specialist（一段规则 + 一份工具清单 + 有上限的循环），
 * 这里单独用它，没有协调者。专员的定义在 AppServiceProvider（capstone.orders）。
 */
final class OrderAssistantController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate(['question' => ['required', 'string', 'max:1000']]);
        $trace = [];

        try {
            /** @var Specialist $orders */
            $orders = app('capstone.orders');
            $result = $orders->answer($validated['question'], $request->user(), new CallBudget(Specialist::MAX_ROUNDS), $trace);
        } catch (Throwable $e) {
            Log::warning('ai.orders.failed', ['exception_type' => get_class($e)]);
            $result = ['error' => 'failed'];
        }
        if (isset($result['error'])) {
            return response()->json(['error' => '暂时无法查询，请稍后重试。'], 502);
        }

        return response()->json(['text' => $result['answer'],
            'tool_calls' => array_values(array_column(array_filter($trace, static fn (array $t): bool => $t['type'] === 'tool'), 'name'))]);
    }
}
