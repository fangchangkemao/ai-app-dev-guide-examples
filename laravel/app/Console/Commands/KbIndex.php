<?php

namespace App\Console\Commands;

use App\Rag\KbIndexer;
use Illuminate\Console\Command;

/** 第 6 章 RAG：php artisan kb:index ../ch06-rag/docs（会请求 Embeddings 接口，产生费用）。 */
final class KbIndex extends Command
{
    protected $signature = 'kb:index {directory : 存放 Markdown 文档的目录}';

    protected $description = '把目录下的 Markdown 文档切块、向量化并写入知识库';

    public function handle(KbIndexer $indexer): int
    {
        $files = glob(rtrim($this->argument('directory'), '/').'/*.md') ?: [];
        foreach ($files as $file) {
            $doc = self::parse(file_get_contents($file));
            $count = $indexer->index(basename($file), $doc['title'], $doc['audience'], $doc['body']);
            $this->line(basename($file).": {$count} 个片段（{$doc['audience']}）");
        }

        return self::SUCCESS;
    }

    /**
     * 文档开头可以有一段「key: value」形式的说明（title、audience），用 --- 包起来。
     * 正文保留原来的行号（说明部分换成空行），片段的起止行才能对上原文件。
     *
     * @return array{title: string, audience: string, body: string}
     */
    public static function parse(string $content): array
    {
        $meta = ['title' => '', 'audience' => 'public'];
        $lines = explode("\n", str_replace("\r\n", "\n", $content));
        if (($lines[0] ?? '') === '---') {
            foreach ($lines as $i => $line) {
                $lines[$i] = '';
                if ($i > 0 && $line === '---') {
                    break;
                }
                if (preg_match('/\A(title|audience):\s*(.+?)\s*\z/u', $line, $match) === 1) {
                    $meta[$match[1]] = $match[2];
                }
            }
        }

        return $meta + ['body' => implode("\n", $lines)];
    }
}
