<?php

namespace Tests\Feature\Ch10;

use App\Capstone\TicketDrafter;
use App\Models\AiAuditLog;
use App\Models\Chat;
use App\Models\ChatTurn;
use App\Models\Order;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/** 10-7 AI 工单助手：从对话生成草稿，人确认后才成为工单。 */
class TicketDraftTest extends CapstoneTestCase
{
    private const DRAFT = ['title' => '订单 EX20261201 发货后未收到', 'category' => 'order', 'summary' => '订单显示已发货两周，用户仍未收到，希望人工跟进。', 'order_no' => 'EX20261201'];

    private function chat(?User $user = null): Chat
    {
        $user ??= $this->user;
        Order::query()->create(['user_id' => $user->id, 'order_no' => 'EX20261201', 'item' => '机械键盘', 'status' => 'shipped', 'paid_at' => '2026-12-01 09:00:00']);
        $chat = Chat::query()->create(['user_id' => $user->id]);
        $chat->turns()->create(['status' => ChatTurn::COMPLETE, 'user_message' => '订单 EX20261201 发货两周了还没到，我邮箱 dev@example.com', 'assistant_message' => '建议联系人工客服。']);
        $chat->turns()->create(['status' => ChatTurn::FAILED, 'user_message' => '中断的一轮']);

        return $chat;
    }

    private function draft(Chat $chat)
    {
        return $this->actingAs($this->user)->postJson("/ai/chats/{$chat->id}/ticket-draft");
    }

    public function test_draft_is_saved_as_a_draft_not_as_a_ticket(): void
    {
        $chat = $this->chat();
        $this->fakeModel($this->jsonText(self::DRAFT));

        $this->draft($chat)->assertCreated()->assertJson(['status' => 'draft', 'source' => 'draft', 'title' => self::DRAFT['title'],
            'body' => self::DRAFT['summary'], 'category' => 'order', 'order_no' => 'EX20261201']);

        $this->assertSame(0, SupportTicket::query()->where('status', 'open')->count());
        // 发给模型的是脱敏后的、完整的轮次
        $this->assertSame([['user' => '订单 EX20261201 发货两周了还没到，我邮箱 [email]', 'assistant' => '建议联系人工客服。']],
            json_decode($this->modelRequest()['input'], true));
        $this->assertSame(TicketDrafter::schema(), $this->modelRequest()['text']['format']['schema']);
        $this->assertSame(["chat:{$chat->id}"], AiAuditLog::query()->sole()->sources);
    }

    public function test_person_confirms_and_may_edit_before_it_becomes_a_ticket(): void
    {
        $chat = $this->chat();
        $this->fakeModel($this->jsonText(self::DRAFT));
        $id = $this->draft($chat)->json('id');

        $this->actingAs($this->user)->postJson("/ai/tickets/{$id}/confirm", ['approve' => true, 'title' => '键盘两周未到'])
            ->assertOk()->assertJson(['status' => 'open', 'title' => '键盘两周未到', 'body' => self::DRAFT['summary']]);
        // 已经确认过的不能再确认；确认这一步没有请求模型
        $this->actingAs($this->user)->postJson("/ai/tickets/{$id}/confirm", ['approve' => false])->assertStatus(409);
        Http::assertSentCount(1);
    }

    public function test_rejected_draft_is_discarded(): void
    {
        $chat = $this->chat();
        $this->fakeModel($this->jsonText(self::DRAFT));
        $id = $this->draft($chat)->json('id');

        $this->actingAs($this->user)->postJson("/ai/tickets/{$id}/confirm", ['approve' => false])->assertOk()->assertJsonPath('status', 'discarded');
        $this->assertSame(0, SupportTicket::query()->where('status', 'open')->count());
    }

    public static function badDrafts(): array
    {
        return [
            '不是 JSON' => ['这是一张工单……'],
            '分类不在允许值内' => [json_encode(['category' => 'urgent'] + self::DRAFT)],
            '多了字段' => [json_encode(self::DRAFT + ['priority' => 'high'])],
            '标题过长' => [json_encode(['title' => str_repeat('长', 61)] + self::DRAFT, JSON_UNESCAPED_UNICODE)],
            '订单号没在对话里出现' => [json_encode(['order_no' => 'EX20269999'] + self::DRAFT)],
        ];
    }

    #[DataProvider('badDrafts')]
    public function test_drafts_that_fail_the_checks_are_not_saved(string $modelText): void
    {
        $chat = $this->chat();
        $this->fakeModel($this->text($modelText));

        $this->draft($chat)->assertStatus(502);
        $this->assertSame(0, SupportTicket::query()->count());
    }

    public function test_order_number_must_belong_to_the_user(): void
    {
        $chat = $this->chat();
        $other = User::factory()->create();
        Order::query()->create(['user_id' => $other->id, 'order_no' => 'EX20261202', 'item' => '鼠标', 'status' => 'paid', 'paid_at' => '2026-12-02 09:00:00']);
        $chat->turns()->create(['status' => ChatTurn::COMPLETE, 'user_message' => '顺便帮我看下 EX20261202', 'assistant_message' => '好的。']);
        $this->fakeModel($this->jsonText(['order_no' => 'EX20261202'] + self::DRAFT));

        $this->draft($chat)->assertStatus(502);
        $this->assertSame(['order_no 不是这位用户的订单'],
            TicketDrafter::businessErrors(['order_no' => 'EX20261202'] + self::DRAFT, '…EX20261202…', $this->user->id));
    }

    public function test_only_the_owner_can_draft_or_confirm_and_an_empty_chat_calls_no_model(): void
    {
        $chat = $this->chat();
        $this->fakeModel($this->jsonText(self::DRAFT));
        $id = $this->draft($chat)->json('id');
        $other = User::factory()->create();

        $this->actingAs($other)->postJson("/ai/chats/{$chat->id}/ticket-draft")->assertNotFound();
        $this->actingAs($other)->postJson("/ai/tickets/{$id}/confirm", ['approve' => true])->assertNotFound();

        $empty = Chat::query()->create(['user_id' => $this->user->id]);
        $this->draft($empty)->assertStatus(502);
        Http::assertSentCount(1);
    }
}
