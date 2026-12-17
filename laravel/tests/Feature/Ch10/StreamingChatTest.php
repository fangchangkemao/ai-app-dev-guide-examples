<?php

namespace Tests\Feature\Ch10;

use App\Ai\StreamTransport;
use App\Capstone\ChatHistory;
use App\Capstone\ResponseStream;
use App\Models\Chat;
use App\Models\ChatTurn;
use App\Models\User;
use App\Rag\TokenCounter;
use App\Support\ContextBudget;
use Tests\Support\FakeStreamTransport;

/** 10-2 Streaming Chat：会话表、历史按预算裁剪、中断处理。上游是假的流式连接。 */
class StreamingChatTest extends CapstoneTestCase
{
    private static function sse(array ...$events): string
    {
        return implode('', array_map(static fn (array $e): string => 'data: '.json_encode($e, JSON_UNESCAPED_UNICODE)."\n\n", $events));
    }

    private static function answer(string $text): string
    {
        return self::sse(['type' => 'response.output_text.delta', 'delta' => $text], ['type' => 'response.completed',
            'response' => ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]]]);
    }

    private function chat(): Chat
    {
        return Chat::query()->create(['user_id' => $this->user->id]);
    }

    /** @return list<array> 浏览器收到的 NDJSON 逐行解码 */
    private function send(Chat $chat, string $message, FakeStreamTransport $transport): array
    {
        $this->app->instance(StreamTransport::class, $transport);
        $response = $this->actingAs($this->user)->postJson("/ai/chats/{$chat->id}/messages", ['message' => $message])->assertOk();
        $out = '';
        ob_start(static function (string $buffer) use (&$out): string {
            $out .= $buffer;

            return '';
        });
        $response->baseResponse->sendContent();
        ob_end_clean();

        return array_map(static fn (string $line): array => json_decode($line, true), array_values(array_filter(explode("\n", $out))));
    }

    public function test_a_turn_is_streamed_and_stored(): void
    {
        $id = $this->actingAs($this->user)->postJson('/ai/chats')->assertCreated()->json('id');
        $chat = Chat::query()->findOrFail($id);

        $events = $this->send($chat, '队列任务会重试几次？', $transport = new FakeStreamTransport([self::answer('看 tries 的设置。')]));

        $this->assertSame([['type' => 'delta', 'text' => '看 tries 的设置。'], ['type' => 'done']], $events);
        $this->assertSame([['role' => 'user', 'content' => '队列任务会重试几次？']], $transport->payload['input']);
        $this->assertTrue($transport->payload['stream']);
        $this->actingAs($this->user)->getJson("/ai/chats/{$id}")->assertOk()->assertExactJson(['id' => $id, 'turns' => [
            ['status' => 'complete', 'user' => '队列任务会重试几次？', 'assistant' => '看 tries 的设置。'],
        ]]);
    }

    public function test_earlier_complete_turns_are_sent_as_history_and_failed_ones_are_not(): void
    {
        $chat = $this->chat();
        $chat->turns()->create(['status' => ChatTurn::COMPLETE, 'user_message' => '第一问', 'assistant_message' => '第一答']);
        $chat->turns()->create(['status' => ChatTurn::FAILED, 'user_message' => '中断的那一问']);

        $this->send($chat, '第二问', $transport = new FakeStreamTransport([self::answer('第二答')]));

        $this->assertSame([
            ['role' => 'user', 'content' => '第一问'], ['role' => 'assistant', 'content' => '第一答'],
            ['role' => 'user', 'content' => '第二问'],
        ], $transport->payload['input']);
    }

    public function test_interrupted_stream_marks_the_turn_failed_and_keeps_no_partial_answer(): void
    {
        $chat = $this->chat();
        $partial = self::sse(['type' => 'response.output_text.delta', 'delta' => '说到一半']);

        $events = $this->send($chat, '问题', new FakeStreamTransport([$partial], completes: false));

        $this->assertSame(['delta', 'error'], array_column($events, 'type'));
        $this->assertSame([ChatTurn::FAILED, null], [$chat->turns()->sole()->status, $chat->turns()->sole()->assistant_message]);
    }

    public function test_upstream_error_status_marks_the_turn_failed(): void
    {
        $chat = $this->chat();

        $events = $this->send($chat, '问题', new FakeStreamTransport(['{"error":{"message":"上游错误正文"}}'], status: 429));

        $this->assertSame(['error'], array_column($events, 'type'));
        $this->assertSame(ChatTurn::FAILED, $chat->turns()->sole()->status);
    }

    public function test_reading_stops_when_the_browser_has_gone(): void
    {
        $chunks = [self::sse(['type' => 'response.output_text.delta', 'delta' => '一']), self::answer('二')];
        $seen = 0;
        $stream = new ResponseStream(new FakeStreamTransport($chunks), function () use (&$seen): bool {
            return ++$seen > 1; // 第一块到的时候还在，第二块到的时候已经断开
        });
        $deltas = [];

        $answer = $stream->read('test-key', ['model' => 'test-model'], function (string $delta) use (&$deltas): void {
            $deltas[] = $delta;
        });

        $this->assertSame([null, ['一']], [$answer, $deltas]);
    }

    public function test_messages_are_redacted_before_they_are_sent_but_stored_as_typed(): void
    {
        $chat = $this->chat();

        $this->send($chat, '我的邮箱是 dev@example.com', $transport = new FakeStreamTransport([self::answer('好的。')]));

        $this->assertSame('我的邮箱是 [email]', $transport->payload['input'][0]['content']);
        $this->assertSame('我的邮箱是 dev@example.com', $chat->turns()->sole()->user_message);
    }

    public function test_history_is_trimmed_from_the_oldest_turn_to_fit_the_budget(): void
    {
        // 假计数器：一个字符算一个 Token
        $history = new ChatHistory(new class implements TokenCounter
        {
            public function count(string $text): int
            {
                return mb_strlen($text);
            }
        });
        $turns = [
            ['user' => str_repeat('早', 30), 'assistant' => str_repeat('答', 30)],
            ['user' => str_repeat('中', 20), 'assistant' => str_repeat('答', 20)],
            ['user' => str_repeat('近', 10), 'assistant' => str_repeat('答', 10)],
        ];
        $fixed = ['instructions' => 20, 'output_reserve' => 50];

        // 预算 140：固定 70 + 新消息 5 = 75，最近一轮 20（95）、中间一轮 40（135）装得下，最早一轮 60 装不下
        $input = $history->fit($turns, '新的问题？', new ContextBudget(140), $fixed);
        $this->assertSame(['中', '答', '近', '答', '新'], array_map(fn (array $m): string => mb_substr($m['content'], 0, 1), $input));

        // 中间一轮装不下就停，不会跳过它去装更早、更短的一轮：留下的历史是连续的
        $gap = [['user' => '早', 'assistant' => '答'], ['user' => str_repeat('中', 80), 'assistant' => '答'], ['user' => '近', 'assistant' => '答']];
        $this->assertSame(['近', '答', '新的问题？'], array_column($history->fit($gap, '新的问题？', new ContextBudget(100), $fixed), 'content'));

        // 预算刚好只够新消息
        $this->assertCount(1, $history->fit($turns, '新的问题？', new ContextBudget(75), $fixed));
        // 连新消息都装不下
        $this->assertNull($history->fit($turns, '新的问题？', new ContextBudget(74), $fixed));
    }

    public function test_message_that_cannot_fit_is_rejected_before_any_stream_starts(): void
    {
        config(['services.chat.context_tokens' => 1100]); // 留给回答 1024，剩下的装不下指令和这条消息
        $chat = $this->chat();
        $this->app->instance(StreamTransport::class, $transport = new FakeStreamTransport([]));

        $this->actingAs($this->user)->postJson("/ai/chats/{$chat->id}/messages", ['message' => str_repeat('长', 200)])->assertStatus(422);
        $this->assertNull($transport->payload);
        $this->assertSame(0, $chat->turns()->count());
    }

    public function test_only_the_owner_can_use_a_chat(): void
    {
        $chat = $this->chat();
        $other = User::factory()->create();
        $this->app->instance(StreamTransport::class, new FakeStreamTransport([]));

        $this->actingAs($other)->getJson("/ai/chats/{$chat->id}")->assertNotFound();
        $this->actingAs($other)->postJson("/ai/chats/{$chat->id}/messages", ['message' => '问题'])->assertNotFound();
    }
}
