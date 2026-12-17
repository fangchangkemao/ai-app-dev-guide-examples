<?php

namespace App\Capstone;

/** 10-8：从 unified diff 里取出每个文件新增的行（新文件里的行号 => 内容）。只认 git diff 的常见写法。 */
final class DiffParser
{
    /** @return array<string, array<int, string>> 文件路径 => [行号 => 新增的那一行] */
    public static function addedLines(string $diff): array
    {
        $files = [];
        $file = null;
        $line = 0;
        $inHunk = false;

        foreach (preg_split('/\R/', $diff) as $text) {
            if (preg_match('/\A\+\+\+ (?:b\/)?(\S+)/', $text, $m) === 1 && ! $inHunk) {
                $file = $m[1] === '/dev/null' ? null : $m[1];
            } elseif (str_starts_with($text, 'diff --git ') || (str_starts_with($text, '--- ') && ! $inHunk)) {
                $inHunk = false;
            } elseif (preg_match('/\A@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $text, $m) === 1) {
                $line = (int) $m[1];
                $inHunk = true;
            } elseif ($inHunk && $file !== null) {
                if (str_starts_with($text, '+')) {
                    $files[$file][$line++] = substr($text, 1);
                } elseif (str_starts_with($text, ' ') || $text === '') {
                    $line++;
                } elseif (! str_starts_with($text, '-') && ! str_starts_with($text, '\\')) {
                    $inHunk = false;
                }
            }
        }

        return $files;
    }
}
