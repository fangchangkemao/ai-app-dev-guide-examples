<?php

namespace App\Support;

/**
 * 3-4「Context Engineering：上下文工程」：为「进展摘要」选材料。
 *
 * 文章用文字描述了规则，没有给出代码；这里按文字实现：
 * - 用作者 ID 识别楼主，不看回复里自称的身份；
 * - 只选对列表受众可见的楼主补充（这里的受众是公开列表，所以只要 public）；
 * - 按时间从早到晚排列。
 * 返回值可以直接交给 buildSummaryPrompt($body, $updates)（3-5）。
 */
final class ThreadMaterial
{
    /**
     * @param array{author_id: int, body: string} $post
     * @param list<array{id: int, author_id: int, body: string, created_at: string, visibility: string}> $replies
     * @return array{body: string, updates: list<string>, selected_reply_ids: list<int>}
     */
    public static function forPublicProgressSummary(array $post, array $replies): array
    {
        $selected = array_values(array_filter(
            $replies,
            static fn (array $reply): bool => $reply['author_id'] === $post['author_id']
                && $reply['visibility'] === 'public',
        ));
        usort($selected, static fn (array $a, array $b): int => strcmp($a['created_at'], $b['created_at']));

        return [
            'body' => $post['body'],
            'updates' => array_column($selected, 'body'),
            // 排查时用来区分「补充没有选进来」和「选进来了，模型却漏写」
            'selected_reply_ids' => array_column($selected, 'id'),
        ];
    }
}
