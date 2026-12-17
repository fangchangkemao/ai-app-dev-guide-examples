<?php

namespace App\Rag;

/**
 * 默认实现：用 UTF-8 字节数代替 Token 数。
 *
 * 前提：分词器按字节合并，每个 Token 至少覆盖一个字节。前提成立时 Token 数不超过字节数，
 * 按它装箱不会超预算，但会少装。所选模型的分词器是否满足这个前提、少装多少，本仓库没有核对。
 * 要按真实 Token 数装箱，换成所选模型的分词器或计数接口，并在容器里重新绑定 TokenCounter。
 */
final class ByteUpperBoundTokenCounter implements TokenCounter
{
    public function count(string $text): int
    {
        return strlen($text);
    }
}
