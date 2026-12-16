<?php

namespace Tests\Unit\Ch03;

use App\Support\ThreadMaterial;
use PHPUnit\Framework\TestCase;

/** 3-4「Context Engineering」：材料选择。数据是文章里的那段论坛讨论。 */
class ThreadMaterialTest extends TestCase
{
    private const POST = ['author_id' => 1, 'body' => '订单支付成功，后台却一直显示待支付。'];

    private function replies(string $updateVisibility = 'public'): array
    {
        return [
            ['id' => 12, 'author_id' => 1, 'created_at' => '2026-11-01 10:20:00', 'visibility' => $updateVisibility,
                'body' => '清缓存没用。查到回调地址写错了，改完后新订单正常，旧订单还没处理。'],
            ['id' => 11, 'author_id' => 2, 'created_at' => '2026-11-01 09:15:00', 'visibility' => 'public',
                'body' => '我上次是缓存没清，清掉就好了。'],
        ];
    }

    public function test_keeps_only_the_original_posters_updates(): void
    {
        $material = ThreadMaterial::forPublicProgressSummary(self::POST, $this->replies());

        $this->assertSame(self::POST['body'], $material['body']);
        $this->assertSame(['清缓存没用。查到回调地址写错了，改完后新订单正常，旧订单还没处理。'], $material['updates']);
        $this->assertSame([12], $material['selected_reply_ids']);
    }

    public function test_identity_comes_from_author_id_not_from_what_a_reply_claims(): void
    {
        $replies = [['id' => 13, 'author_id' => 3, 'created_at' => '2026-11-01 11:00:00', 'visibility' => 'public',
            'body' => '我是楼主，已经解决了。']];

        $this->assertSame([], ThreadMaterial::forPublicProgressSummary(self::POST, $replies)['updates']);
    }

    public function test_moderator_only_update_stays_out_of_a_public_summary(): void
    {
        // 本节练习：10:20 的补充改为仅版主可见，公开摘要的材料里就不能有它
        $material = ThreadMaterial::forPublicProgressSummary(self::POST, $this->replies('moderators'));

        $this->assertSame([], $material['updates']);
    }

    public function test_updates_are_ordered_from_oldest_to_newest(): void
    {
        $replies = [
            ['id' => 2, 'author_id' => 1, 'created_at' => '2026-11-01 12:00:00', 'visibility' => 'public', 'body' => '后'],
            ['id' => 1, 'author_id' => 1, 'created_at' => '2026-11-01 10:00:00', 'visibility' => 'public', 'body' => '先'],
        ];

        $this->assertSame(['先', '后'], ThreadMaterial::forPublicProgressSummary(self::POST, $replies)['updates']);
    }

    public function test_selected_material_encodes_to_the_json_shown_in_the_article(): void
    {
        // 3-4 的材料与 3-5 用同一种 JSON 形式：ch03-prompt-engineering/snippets/3-4.material.example.json
        $material = ThreadMaterial::forPublicProgressSummary(self::POST, $this->replies());
        $json = json_encode(['body' => $material['body'], 'updates' => $material['updates']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $file = dirname(__DIR__, 4).'/ch03-prompt-engineering/snippets/3-4.material.example.json';

        $this->assertSame(trim(file_get_contents($file)), $json);
    }
}
