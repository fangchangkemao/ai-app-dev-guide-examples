<?php

namespace App\Rag;

/** 文本占多少 Token。实现应当用所选模型的计数方式（1-2）。 */
interface TokenCounter
{
    public function count(string $text): int;
}
