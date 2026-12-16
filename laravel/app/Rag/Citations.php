<?php

namespace App\Rag;

/**
 * 第 6 章 RAG：检查回答里的引用编号。
 *
 * 模型给出的编号只是它的说法。每个编号都必须能对回本次放进上下文的片段，
 * 对不回去就整条回答不用——带着查不到出处的引用上屏，比不回答更糟。
 */
final class Citations
{
    public const BAD_SHAPE = '回答不是约定的形状';

    /**
     * @param mixed $answer 解码后的模型输出，形状见 KbAnswerer::schema()
     * @param list<int> $available 本次放进上下文的片段编号
     * @return list<string> 错误说明；为空表示通过
     */
    public static function errors(mixed $answer, array $available): array
    {
        if (!is_array($answer) || !is_bool($answer['answerable'] ?? null) || !is_string($answer['answer'] ?? null)
            || !is_array($answer['citations'] ?? null) || !array_is_list($answer['citations'])) {
            return [self::BAD_SHAPE];
        }

        $errors = [];
        foreach ($answer['citations'] as $number) {
            if (!is_int($number) || !in_array($number, $available, true)) {
                $errors[] = '引用了不存在的片段编号';
                break;
            }
        }
        // 正文里写的 [n] 也要查：只检查 citations 数组，模型仍可能在句子里编一个编号
        preg_match_all('/\[(\d+)\]/', $answer['answer'], $matches);
        $inline = array_map('intval', $matches[1]);
        if (array_diff($inline, $available) !== []) {
            $errors[] = '正文里出现了不存在的片段编号';
        }
        if (array_diff($inline, $answer['citations']) !== []) {
            $errors[] = '正文里的编号没有列入 citations';
        }

        if ($answer['answerable'] && $answer['citations'] === []) {
            $errors[] = '给出了回答却没有任何引用';
        }
        if (!$answer['answerable'] && $answer['citations'] !== []) {
            $errors[] = '声明无法回答却带了引用';
        }

        return $errors;
    }
}
