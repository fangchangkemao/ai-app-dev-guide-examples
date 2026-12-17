<?php

namespace App\Console\Commands;

use App\Ai\AiUnavailable;
use App\Capstone\DiffReviewer;
use App\Exceptions\StructuredOutputException;
use Illuminate\Console\Command;

/**
 * 10-8：git diff > change.diff && php artisan ai:review change.diff --user=1
 * 会请求生成模型，产生费用；调用记在 --user 名下。只输出意见，不改任何文件。
 */
final class AiReview extends Command
{
    protected $signature = 'ai:review {diff : unified diff 文件} {--user= : 调用记在哪个用户名下（用户 ID）} {--json : 输出 JSON}';

    protected $description = '按 ch08-ai-coding/review-checklist.json 评审一份 diff，输出结构化意见';

    public function handle(DiffReviewer $reviewer): int
    {
        if (! ctype_digit((string) $this->option('user')) || ! is_file($this->argument('diff'))) {
            $this->error('请给出存在的 diff 文件，并用 --user 指定用户 ID');

            return self::INVALID;
        }

        try {
            $comments = $reviewer->review(file_get_contents($this->argument('diff')), (int) $this->option('user'));
        } catch (StructuredOutputException $e) {
            $this->error('模型给出的意见没通过检查，已全部丢弃：'.implode('；', $e->errors));

            return self::FAILURE;
        } catch (AiUnavailable $e) {
            $this->error('没有拿到评审结果：'.$e->reason);

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($comments, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } elseif ($comments === []) {
            $this->info('没有意见。这不代表没有问题：模型只看了 diff 里新增的行。');
        } else {
            $this->table(['file', 'line', 'checklist_id', 'problem', 'evidence'], $comments);
        }

        return self::SUCCESS;
    }
}
