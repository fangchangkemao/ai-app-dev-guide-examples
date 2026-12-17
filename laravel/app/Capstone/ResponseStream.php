<?php

namespace App\Capstone;

use App\Ai\StreamTransport;
use App\Support\ResponseText;
use App\Support\SseDecoder;
use Closure;
use RuntimeException;
use Throwable;

/**
 * 10-2：读一次流式响应。事件的处理规则与 2-4 的 StreamSummaryController 相同，
 * 这里把它从控制器里拿出来，并在结束时把完整的回答交还给调用方（对话要存下来）。
 */
final class ResponseStream
{
    /** @param (Closure(): bool)|null $clientGone 浏览器是否已经断开；默认用 connection_aborted() */
    public function __construct(private readonly StreamTransport $transport, private readonly ?Closure $clientGone = null)
    {
    }

    /**
     * @param callable(string): void $onDelta 每来一段文字调用一次
     * @return string|null 完整的回答；上游出错、流中断、拒答、空回答、浏览器已断开时为 null
     */
    public function read(string $key, array $payload, callable $onDelta): ?string
    {
        $decoder = new SseDecoder();
        $text = null;
        $gone = $this->clientGone ?? static fn (): bool => connection_aborted() === 1;

        $ok = $this->transport->stream($key, json_encode($payload + ['stream' => true], JSON_THROW_ON_ERROR),
            static function (int $status, string $chunk) use ($decoder, $onDelta, $gone, &$text): bool {
                try {
                    if ($gone() || $status < 200 || $status >= 300) {
                        return false; // 没人在看了，或上游返回的是错误：不再读
                    }
                    foreach ($decoder->push($chunk) as $data) {
                        if ($text !== null) {
                            continue;
                        }
                        $event = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
                        $type = $event['type'] ?? '';
                        if ($type === 'response.output_text.delta') {
                            $onDelta($event['delta']);
                        } elseif ($type === 'response.completed') {
                            $text = ResponseText::extract($event['response']); // 拒答、空回答在这里抛出
                        } elseif (in_array($type, ['response.failed', 'response.incomplete', 'error'], true)) {
                            throw new RuntimeException('上游生成未完成');
                        }
                    }

                    return true;
                } catch (Throwable) {
                    $text = null;

                    return false;
                }
            });

        return $ok ? $text : null;
    }
}
