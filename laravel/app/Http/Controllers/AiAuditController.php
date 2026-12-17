<?php

namespace App\Http\Controllers;

use App\Models\AiAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 9-8 权限与审计：查询审计记录。只有 GET，没有写入的路由。
 *
 * 默认只能看自己的；带 user_id 看别人的，需要在 services.ai.auditor_user_ids 名单里。
 */
final class AiAuditController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['sometimes', 'integer'],
            'task' => ['sometimes', 'string', 'max:50'],
            'date' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $userId = (int) ($validated['user_id'] ?? $request->user()->id);
        abort_unless($userId === $request->user()->id
            || in_array($request->user()->id, (array) config('services.ai.auditor_user_ids'), true), 403);

        $logs = AiAuditLog::query()->where('user_id', $userId)
            ->when(isset($validated['task']), fn ($q) => $q->where('task', $validated['task']))
            ->when(isset($validated['date']), fn ($q) => $q->whereDate('created_at', $validated['date']))
            ->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $logs->map(fn (AiAuditLog $log): array => $log->only(
            ['id', 'user_id', 'ai_call_id', 'task', 'outcome', 'model', 'prompt_version', 'input_hash', 'sources', 'redactions', 'violations'],
        ) + ['created_at' => $log->created_at->toIso8601String()])]);
    }
}
