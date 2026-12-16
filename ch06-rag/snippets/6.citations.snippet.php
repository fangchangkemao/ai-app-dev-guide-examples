<?php
// 第 6 章：引用编号必须能对回本次放进上下文的片段。完整代码：laravel/app/Rag/Citations.php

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
