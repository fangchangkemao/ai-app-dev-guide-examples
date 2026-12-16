<?php

namespace App\Http\Controllers;

use App\Agent\Team\Coordinator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 7-7 多智能体协作：一个协调者 + 两个只读专员（购买记录、知识库）。 */
final class SupportTeamController extends Controller
{
    public function __invoke(Request $request, Coordinator $team): JsonResponse
    {
        $validated = $request->validate(['question' => ['required', 'string', 'max:1000']]);

        $result = $team->answer($validated['question'], $request->user());

        return response()->json([
            'status' => $result['status'],
            'stop_reason' => $result['stop_reason'],
            'text' => $result['text'],
            'model_calls' => $result['model_calls'],
            'steps' => array_map(
                static fn (array $t): string => $t['agent'].':'.$t['type'].(isset($t['name']) ? ':'.$t['name'] : ''),
                $result['trace'],
            ),
        ]);
    }
}
