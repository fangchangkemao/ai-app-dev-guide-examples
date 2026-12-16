<?php

namespace Tests\Unit\Ch02;

use App\Support\SseDecoder;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SseDecoderTest extends TestCase
{
    public function test_emits_event_only_after_blank_line(): void
    {
        $decoder = new SseDecoder();

        $this->assertSame([], $decoder->push("data: {\"type\":\"a\"}\n"));
        $this->assertSame(['{"type":"a"}'], $decoder->push("\n"));
    }

    public function test_handles_chunks_split_in_the_middle_of_a_line(): void
    {
        $decoder = new SseDecoder();

        $this->assertSame([], $decoder->push('data: {"type":"response.output_text.del'));
        $this->assertSame([], $decoder->push("ta\",\"delta\":\"你\"}\n"));
        $this->assertSame(['{"type":"response.output_text.delta","delta":"你"}'], $decoder->push("\ndata: x\n"));
        $this->assertSame(['x'], $decoder->push("\n"));
    }

    public function test_handles_crlf_multiple_data_lines_and_ignores_other_fields(): void
    {
        $decoder = new SseDecoder();

        $events = $decoder->push("event: message\r\nid: 1\r\n: comment\r\ndata:first\r\ndata: second\r\n\r\n");

        $this->assertSame(["first\nsecond"], $events);
    }

    public function test_blank_lines_without_data_emit_nothing(): void
    {
        $this->assertSame([], (new SseDecoder())->push("\n\nevent: ping\n\n"));
    }

    public function test_rejects_oversized_event(): void
    {
        $decoder = new SseDecoder();
        // 同一个事件（没有空行分隔）的多行 data 累计超过 2 MiB。
        $line = 'data: '.str_repeat('a', 1536 * 1024)."\n";
        $this->assertSame([], $decoder->push($line));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('流式事件过大');
        $decoder->push($line);
    }

    public function test_rejects_oversized_line_without_newline(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('流式行过大');

        (new SseDecoder())->push(str_repeat('a', 2 * 1024 * 1024 + 1));
    }
}
