<?php

namespace App\Support;

use RuntimeException;

// 本章仅解析上游 SSE 的 data 字段，事件类型由 JSON 内的 type 判断。
final class SseDecoder
{
    private string $buffer = '';
    private array $data = [];
    private int $eventBytes = 0;

    public function push(string $chunk): array
    {
        $this->buffer .= $chunk;
        $events = [];

        while (($position = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $position);
            $this->buffer = substr($this->buffer, $position + 1);
            $line = str_ends_with($line, "\r") ? substr($line, 0, -1) : $line;
            $this->eventBytes += strlen($line);
            if ($this->eventBytes > 2 * 1024 * 1024) {
                throw new RuntimeException('流式事件过大');
            }
            if ($line === '') {
                if ($this->data !== []) {
                    $events[] = implode("\n", $this->data);
                }
                $this->data = [];
                $this->eventBytes = 0;
            } elseif (str_starts_with($line, 'data:')) {
                $value = substr($line, 5);
                $this->data[] = str_starts_with($value, ' ') ? substr($value, 1) : $value;
            }
        }

        if (strlen($this->buffer) > 2 * 1024 * 1024) {
            throw new RuntimeException('流式行过大');
        }

        return $events;
    }
}
