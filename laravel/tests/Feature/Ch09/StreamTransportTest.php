<?php

namespace Tests\Feature\Ch09;

use App\Ai\StreamTransport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeStreamTransport;
use Tests\TestCase;

/**
 * 第 9 章的改造：2-4 流式接口的上游连接换成假实现后，流内的事件转换可以测了。
 * CurlStreamTransport（真的 cURL 调用）不在测试范围内。
 */
class StreamTransportTest extends TestCase
{
    use RefreshDatabase;

    private const DONE = ['type' => 'response.completed', 'response' => ['id' => 'resp_test', 'status' => 'completed',
        'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '你好，世界']]]]]];

    private static function sse(array ...$events): string
    {
        return implode('', array_map(static fn (array $e): string => 'data: '.json_encode($e, JSON_UNESCAPED_UNICODE)."\n\n", $events));
    }

    private static function delta(string $text): array
    {
        return ['type' => 'response.output_text.delta', 'delta' => $text];
    }

    /** @return list<array> 浏览器收到的 NDJSON 逐行解码 */
    private function streamed(FakeStreamTransport $transport): array
    {
        config(['services.openai.key' => 'test-key', 'services.openai.model' => 'test-model']);
        $this->app->instance(StreamTransport::class, $transport);
        $response = $this->actingAs(User::factory()->create())->postJson('/ai/summary/stream', ['post' => '帖子正文']);
        $response->assertOk()->assertHeader('Content-Type', 'application/x-ndjson; charset=utf-8');

        // 控制器每发一行就 ob_flush()，这里在外面接住
        $out = '';
        ob_start(static function (string $buffer) use (&$out): string {
            $out .= $buffer;

            return '';
        });
        $response->baseResponse->sendContent();
        ob_end_clean();

        return array_map(static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", $out))));
    }

    public function test_deltas_are_forwarded_and_completed_becomes_done(): void
    {
        $transport = new FakeStreamTransport([self::sse(self::delta('你好'), self::delta('，世界'), self::DONE)]);

        $this->assertSame([
            ['type' => 'delta', 'text' => '你好'],
            ['type' => 'delta', 'text' => '，世界'],
            ['type' => 'done'],
        ], $this->streamed($transport));
        $this->assertSame('test-key', $transport->key);
        $this->assertTrue($transport->payload['stream']);
        $this->assertSame('帖子正文', $transport->payload['input']);
    }

    public function test_event_split_across_chunks_and_inside_a_character_is_reassembled(): void
    {
        $bytes = self::sse(self::delta('你好'), self::DONE);
        $cut = strpos($bytes, '你') + 1; // 切在「你」的三个字节中间

        $events = $this->streamed(new FakeStreamTransport([substr($bytes, 0, $cut), substr($bytes, $cut)]));

        $this->assertSame([['type' => 'delta', 'text' => '你好'], ['type' => 'done']], $events);
    }

    public function test_connection_dropped_before_completed_ends_with_an_error_line(): void
    {
        $events = $this->streamed(new FakeStreamTransport([self::sse(self::delta('你好'))], completes: false));

        $this->assertSame(['delta', 'error'], array_column($events, 'type'));
    }

    public function test_stream_that_ends_without_completed_is_an_error_even_if_the_connection_closed_cleanly(): void
    {
        $events = $this->streamed(new FakeStreamTransport([self::sse(self::delta('你好'))]));

        $this->assertSame(['delta', 'error'], array_column($events, 'type'));
    }

    public function test_upstream_failure_events_end_with_an_error_line(): void
    {
        foreach (['response.failed', 'response.incomplete', 'error'] as $type) {
            $events = $this->streamed(new FakeStreamTransport([self::sse(self::delta('你好'), ['type' => $type])]));
            $this->assertSame(['delta', 'error'], array_column($events, 'type'), $type);
        }
    }

    public function test_non_2xx_upstream_status_sends_only_an_error_line(): void
    {
        $events = $this->streamed(new FakeStreamTransport(['{"error":{"message":"上游错误正文"}}'], status: 429));

        $this->assertSame(['error'], array_column($events, 'type'));
        $this->assertStringNotContainsString('上游错误正文', json_encode($events, JSON_UNESCAPED_UNICODE));
    }

    public function test_completed_with_a_refusal_is_not_reported_as_done(): void
    {
        $refused = ['type' => 'response.completed', 'response' => ['status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => '不能处理']]]]]];

        $this->assertSame(['error'], array_column($this->streamed(new FakeStreamTransport([self::sse($refused)])), 'type'));
    }

    public function test_events_after_done_are_ignored(): void
    {
        $events = $this->streamed(new FakeStreamTransport([self::sse(self::delta('你好'), self::DONE, self::delta('多余'))]));

        $this->assertSame(['delta', 'done'], array_column($events, 'type'));
    }
}
