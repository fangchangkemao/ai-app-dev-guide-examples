<?php

namespace App\Http\Controllers;

use App\Ai\StreamTransport;
use App\Services\PostSummary;
use App\Support\SseDecoder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class StreamSummaryController extends Controller
{
    public function __invoke(Request $request, PostSummary $summary, StreamTransport $transport)
    {
        $validated = $request->validate(['post' => ['required', 'string', 'max:10000']]);
        // 配置与编码错误应在发出流式响应头之前暴露。
        $key = $summary->key();
        $payload = json_encode($summary->payload($validated['post']) + ['stream' => true], JSON_THROW_ON_ERROR);

        return response()->stream(function () use ($key, $payload, $transport): void {
            ignore_user_abort(true); // 客户端断开后继续执行，便于记录日志、结束上游读取
            $emit = static function (array $event): void {
                echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            };
            $decoder = new SseDecoder();
            $terminal = false;
            $callbackError = null;

            try {
                // 上游连接在 StreamTransport 后面（第 9 章抽出），事件的处理仍与 2-4 原文相同
                $ok = $transport->stream($key, $payload, static function (int $status, string $chunk) use (
                    $decoder, $emit, &$terminal, &$callbackError
                ): bool {
                    try {
                        if (connection_aborted()) {
                            return false;
                        }
                        if ($status < 200 || $status >= 300) {
                            throw new RuntimeException('上游 HTTP 请求失败');
                        }
                        foreach ($decoder->push($chunk) as $data) {
                            if ($terminal) {
                                continue;
                            }
                            $event = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
                            $type = $event['type'] ?? '';
                            if ($type === 'response.output_text.delta') {
                                $emit(['type' => 'delta', 'text' => $event['delta']]);
                            } elseif ($type === 'response.completed') {
                                // 同时识别空回答与拒答，不把 completed 一概当作可展示答案。
                                \App\Support\ResponseText::extract($event['response']);
                                Log::info('ai.summary.stream.completed', [
                                    'response_id' => $event['response']['id'] ?? null,
                                    'usage' => $event['response']['usage'] ?? null,
                                ]);
                                $emit(['type' => 'done']);
                                $terminal = true;
                            } elseif (in_array($type, ['response.failed', 'response.incomplete', 'error'], true)) {
                                throw new RuntimeException('上游生成未完成');
                            }
                        }

                        return true;
                    } catch (Throwable $error) {
                        $callbackError = $error;

                        return false;
                    }
                });
                if ($callbackError || !$ok || !$terminal) {
                    throw new RuntimeException('流中断或缺少完成事件');
                }
            } catch (Throwable $error) {
                Log::warning('ai.summary.stream.failed', ['exception_type' => get_class($error)]);
                if (!$terminal && !connection_aborted()) {
                    $emit(['type' => 'error', 'message' => '生成未完成，已有文字仅为部分结果。']);
                }
            }
        }, 200, [
            'Content-Type' => 'application/x-ndjson; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
