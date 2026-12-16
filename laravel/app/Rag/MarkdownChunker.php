<?php

namespace App\Rag;

use InvalidArgumentException;

/**
 * 第 6 章 RAG：把 Markdown 文档切成检索用的片段。
 *
 * - 先按标题分段：标题行开启新片段，片段记住自己所在的标题路径（如「安装 > 数据库」）；
 * - 再按长度装箱：同一标题下的段落依次装入片段，装不下就另起一个；
 * - 每个片段记录在原文中的起止行号，回答里的引用靠它指回原文。
 * 围栏代码块里以 # 开头的行不是标题；单个段落超长时按行拆开，单行超长则保留整行。
 * Python / Node 版是同一算法，三边用 ch06-rag/chunks.expected.json 比对。
 */
final class MarkdownChunker
{
    /** @return list<array{heading: string, start_line: int, end_line: int, text: string}> */
    public static function split(string $markdown, int $maxChars): array
    {
        if ($maxChars <= 0) {
            throw new InvalidArgumentException('片段长度上限必须大于 0');
        }

        $chunks = [];
        $path = [];      // 当前标题路径，下标是标题级别
        $units = [];     // 当前标题下的段落：[start_line, end_line, text]
        $paragraph = []; // 正在累积的段落：行号 => 文本
        $inFence = false;

        $endParagraph = static function () use (&$paragraph, &$units, $maxChars): void {
            $group = [];
            foreach ($paragraph as $number => $line) {
                $candidate = $group + [$number => $line];
                if ($group !== [] && mb_strlen(implode("\n", $candidate)) > $maxChars) {
                    $units[] = [array_key_first($group), array_key_last($group), implode("\n", $group)];
                    $candidate = [$number => $line];
                }
                $group = $candidate;
            }
            if ($group !== []) {
                $units[] = [array_key_first($group), array_key_last($group), implode("\n", $group)];
            }
            $paragraph = [];
        };

        $endSection = static function () use (&$units, &$chunks, &$path, $maxChars, $endParagraph): void {
            $endParagraph();
            $heading = implode(' > ', $path);
            $current = null;
            foreach ($units as [$start, $end, $text]) {
                if ($current !== null && mb_strlen($current['text']) + 2 + mb_strlen($text) <= $maxChars) {
                    $current['end_line'] = $end;
                    $current['text'] .= "\n\n".$text;

                    continue;
                }
                if ($current !== null) {
                    $chunks[] = $current;
                }
                $current = ['heading' => $heading, 'start_line' => $start, 'end_line' => $end, 'text' => $text];
            }
            if ($current !== null) {
                $chunks[] = $current;
            }
            $units = [];
        };

        $lines = explode("\n", str_replace("\r\n", "\n", $markdown));
        foreach ($lines as $index => $line) {
            $number = $index + 1;
            if (str_starts_with(ltrim($line), '```')) {
                $inFence = !$inFence;
            } elseif (!$inFence && preg_match('/\A(#{1,6})\s+(.+?)\s*\z/u', $line, $match) === 1) {
                $endSection();
                $level = strlen($match[1]);
                $path = array_filter($path, static fn (int $key): bool => $key < $level, ARRAY_FILTER_USE_KEY);
                $path[$level] = $match[2];

                continue;
            } elseif (!$inFence && trim($line) === '') {
                $endParagraph();

                continue;
            }
            $paragraph[$number] = $line;
        }
        $endSection();

        return $chunks;
    }
}
