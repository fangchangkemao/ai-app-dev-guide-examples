<?php

namespace App\Ai;

use Illuminate\Support\Facades\Cache;

/**
 * 9-4 Cache：相同输入的结果缓存。
 *
 * 键 = 模型 + Prompt 版本 + 输入的哈希 + 范围。换模型、改 Prompt、材料变了，都不会读到旧结果。
 * 范围（AiTask::$cacheScope）决定谁和谁共用：
 * - null：不缓存；
 * - 相同的字符串：共用。公开内容可以用同一个值；材料里有只给某个人或某类人看的内容时，
 *   范围里要带上这个人或这类人的标识，否则别人用同样的输入会读到为他生成的结果。
 */
final class ResultCache
{
    public function key(string $model, AiTask $task, string $inputHash): string
    {
        return 'ai.result.'.hash('sha256', implode("\n", [$model, $task->promptVersion, $inputHash, (string) $task->cacheScope]));
    }

    public function get(string $model, AiTask $task, string $inputHash): ?string
    {
        if ($task->cacheScope === null) {
            return null;
        }
        $text = Cache::get($this->key($model, $task, $inputHash));

        return is_string($text) ? $text : null;
    }

    public function put(string $model, AiTask $task, string $inputHash, string $text): void
    {
        if ($task->cacheScope !== null) {
            Cache::put($this->key($model, $task, $inputHash), $text, now()->addSeconds((int) config('services.ai.cache_seconds')));
        }
    }
}
